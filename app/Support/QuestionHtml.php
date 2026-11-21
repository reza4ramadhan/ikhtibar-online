<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Str;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Isi soal berformat (G-05: B, I, Gambar, Arab RTL). SECURITY §8: disanitasi dengan
 * allowlist saat DISIMPAN (model Question) dan lagi saat DITAMPILKAN ke siswa.
 *
 * Yang diizinkan: <p dir>, <br>, <strong>/<b>, <em>/<i>, <img src alt> dengan src hanya
 * dari rute media soal aplikasi ini. Setiap paragraf diberi dir="rtl"/"ltr" eksplisit
 * (bukan dir="auto") supaya CSS bisa memilih font Arab.
 */
class QuestionHtml
{
    public const MEDIA_PATTERN = '#^/media/soal/\d+/[A-Za-z0-9]{40}\.(png|jpe?g|webp)$#';

    private const ARABIC = '\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}';

    public static function sanitize(?string $html): string
    {
        $html = (string) $html;
        if (! static::isHtml($html)) {
            $html = static::fromPlainText($html);
        }

        $config = (new HtmlSanitizerConfig)
            ->allowElement('p', ['dir'])
            ->allowElement('div', ['dir'])
            ->allowElement('br')
            ->allowElement('strong')
            ->allowElement('b')
            ->allowElement('em')
            ->allowElement('i')
            ->allowElement('img', ['src', 'alt'])
            // Pembungkus inline dari browser/Word: tag & atributnya dibuang, ISInya dipertahankan
            // (tanpa ini sanitizer membuang teks di dalam <span style=…> buatan Chrome).
            ->blockElement('span')->blockElement('font')->blockElement('u')->blockElement('a')
            ->blockElement('sub')->blockElement('sup')->blockElement('small')->blockElement('mark')
            ->blockElement('h1')->blockElement('h2')->blockElement('h3')->blockElement('h4')
            ->blockElement('ul')->blockElement('ol')->blockElement('li')->blockElement('blockquote')
            ->blockElement('section')->blockElement('article')
            ->dropElement('script')->dropElement('style')->dropElement('iframe')->dropElement('object')
            ->dropElement('embed')->dropElement('svg')->dropElement('math')->dropElement('template')
            ->allowRelativeMedias()
            ->allowMediaSchemes([])
            ->withMaxInputLength(200_000);

        $clean = (new HtmlSanitizer($config))->sanitize($html);

        return static::normalize($clean);
    }

    public static function isHtml(string $text): bool
    {
        return (bool) preg_match('/<\s*(p|div|br|strong|b|em|i|img|span)\b/i', $text);
    }

    public static function fromPlainText(string $text): string
    {
        $lines = preg_split('/\r?\n/', $text) ?: [];

        return implode('', array_map(
            fn (string $line) => '<p>'.($line === '' ? '<br>' : e($line)).'</p>',
            $lines,
        ));
    }

    public static function toPlainText(?string $html): string
    {
        $text = preg_replace(['#</(p|div)>#i', '#<br\s*/?>#i'], ["\n", "\n"], (string) $html);

        return trim(html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Ada teks atau gambar (untuk cek kelengkapan). */
    public static function hasContent(?string $html): bool
    {
        return static::toPlainText($html) !== '' || str_contains((string) $html, '<img');
    }

    public static function snippet(?string $html, int $limit = 60): string
    {
        $text = preg_replace('/\s+/u', ' ', static::toPlainText($html));

        return Str::limit($text, $limit) ?: (str_contains((string) $html, '<img') ? '(gambar)' : '');
    }

    public static function isRtl(string $text): bool
    {
        return (bool) preg_match('/^[^\p{L}]*['.self::ARABIC.']/u', $text);
    }

    /** div → p, dir eksplisit per paragraf, buang gambar dari luar rute media. */
    private static function normalize(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);
        $xpath = new DOMXPath($doc);
        $body = $doc->getElementsByTagName('body')->item(0);

        foreach (iterator_to_array($xpath->query('//img')) as $img) {
            /** @var DOMElement $img */
            if (! preg_match(self::MEDIA_PATTERN, $img->getAttribute('src'))) {
                $img->parentNode->removeChild($img);
            }
        }

        foreach (iterator_to_array($xpath->query('//div')) as $div) {
            $p = $doc->createElement('p');
            if ($div->hasAttribute('dir')) {
                $p->setAttribute('dir', $div->getAttribute('dir'));
            }
            while ($div->firstChild) {
                $p->appendChild($div->firstChild);
            }
            $div->parentNode->replaceChild($p, $div);
        }

        // Teks lepas di tingkat atas dibungkus paragraf.
        foreach (iterator_to_array($body->childNodes) as $node) {
            if ($node->nodeType === XML_TEXT_NODE && trim($node->textContent) !== ''
                || ($node instanceof DOMElement && $node->tagName !== 'p')) {
                $p = $doc->createElement('p');
                $body->replaceChild($p, $node);
                $p->appendChild($node);
            }
        }

        foreach (iterator_to_array($xpath->query('//p')) as $p) {
            /** @var DOMElement $p */
            $dir = strtolower($p->getAttribute('dir'));
            $p->setAttribute('dir', in_array($dir, ['rtl', 'ltr'], true) ? $dir : (static::isRtl($p->textContent) ? 'rtl' : 'ltr'));
        }

        $out = '';
        foreach ($body->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }
}
