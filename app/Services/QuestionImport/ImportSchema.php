<?php

namespace App\Services\QuestionImport;

/**
 * Skema ketat keluaran AI (GUIDE §10, SECURITY §8): keluaran model = data tak tepercaya.
 * Field yang tidak dikenal ditolak; kalau ada satu saja pelanggaran, seluruh batch gagal.
 *
 * {"questions": [{
 *   "type": "mcq" | "true_false",
 *   "arabic": string (opsional, teks Arab soal),
 *   "body": string (teks soal selain teks Arab),
 *   "options": [{"body": string, "is_correct": bool}],   // true_false: tepat 2, urutan [Benar, Salah]
 *   "confidence": number 0–1,
 *   "notes": string (opsional, catatan untuk pengajar)
 * }]}
 *
 * @phpstan-type ImportedQuestion array{type: string, arabic: string, body: string, options: list<array{body: string, is_correct: bool}>, confidence: float, notes: string}
 */
class ImportSchema
{
    public const MAX_QUESTIONS = 200;

    private const QUESTION_KEYS = ['type', 'arabic', 'body', 'options', 'confidence', 'notes'];

    private const OPTION_KEYS = ['body', 'is_correct'];

    /** @var list<string> */
    private array $errors = [];

    /**
     * @return list<ImportedQuestion>
     *
     * @throws ExtractionFailed
     */
    public function validate(mixed $decoded, ?string $raw = null): array
    {
        $this->errors = [];

        if (! is_array($decoded) || array_is_list($decoded) || array_keys($decoded) !== ['questions']) {
            throw new ExtractionFailed('Format jawaban AI tidak sesuai: harus berupa objek {"questions": [...]}.', $raw);
        }
        $questions = $decoded['questions'];
        if (! is_array($questions) || ! array_is_list($questions)) {
            throw new ExtractionFailed('Format jawaban AI tidak sesuai: "questions" harus berupa daftar.', $raw);
        }
        if ($questions === []) {
            throw new ExtractionFailed('AI tidak menemukan soal pilihan ganda atau benar/salah di PDF ini.', $raw);
        }
        if (count($questions) > self::MAX_QUESTIONS) {
            throw new ExtractionFailed('PDF berisi lebih dari '.self::MAX_QUESTIONS.' soal. Pecah menjadi beberapa file.', $raw);
        }

        $items = [];
        foreach ($questions as $i => $q) {
            $items[] = $this->question($q, 'Soal '.($i + 1));
        }

        if ($this->errors !== []) {
            $shown = array_slice($this->errors, 0, 5);
            $more = count($this->errors) - count($shown);

            throw new ExtractionFailed(
                'Jawaban AI tidak lolos pemeriksaan: '.implode('; ', $shown).($more > 0 ? "; dan {$more} masalah lain" : '').'.',
                $raw,
            );
        }

        return $items;
    }

    /**
     * @return ImportedQuestion|array{} array kosong kalau bukan objek (kesalahan sudah dicatat)
     */
    private function question(mixed $q, string $at): array
    {
        if (! is_array($q) || array_is_list($q)) {
            $this->errors[] = "{$at}: bukan objek";

            return [];
        }
        $this->rejectUnknown($q, self::QUESTION_KEYS, $at);

        $type = $q['type'] ?? null;
        if (! in_array($type, ['mcq', 'true_false'], true)) {
            $this->errors[] = "{$at}: jenis soal tidak dikenal";
            $type = 'mcq';
        }

        $arabic = $this->string($q, 'arabic', $at, 5000, required: false);
        $body = $this->string($q, 'body', $at, 5000, required: true);
        if (trim($arabic) === '' && trim($body) === '') {
            $this->errors[] = "{$at}: teks soal kosong";
        }
        $notes = $this->string($q, 'notes', $at, 1000, required: false);

        $confidence = $q['confidence'] ?? null;
        if (! is_int($confidence) && ! is_float($confidence) || $confidence < 0 || $confidence > 1) {
            $this->errors[] = "{$at}: confidence harus angka 0–1";
            $confidence = 0;
        }

        $options = [];
        $rawOptions = $q['options'] ?? null;
        if (! is_array($rawOptions) || ! array_is_list($rawOptions)) {
            $this->errors[] = "{$at}: opsi harus berupa daftar";
            $rawOptions = [];
        }
        [$min, $max] = $type === 'true_false' ? [2, 2] : [2, 8];
        if (count($rawOptions) < $min || count($rawOptions) > $max) {
            $this->errors[] = $type === 'true_false' ? "{$at}: soal benar/salah harus punya tepat 2 opsi" : "{$at}: jumlah opsi harus 2–8";
        }
        foreach (array_slice($rawOptions, 0, 8) as $j => $o) {
            $oat = $at.' opsi '.chr(65 + $j);
            if (! is_array($o) || array_is_list($o)) {
                $this->errors[] = "{$oat}: bukan objek";

                continue;
            }
            $this->rejectUnknown($o, self::OPTION_KEYS, $oat);
            $text = $this->string($o, 'body', $oat, 2000, required: true);
            if (trim($text) === '' && $type === 'mcq') {
                $this->errors[] = "{$oat}: teks kosong";
            }
            if (! is_bool($o['is_correct'] ?? null)) {
                $this->errors[] = "{$oat}: is_correct harus true/false";
            }
            $options[] = ['body' => trim($text), 'is_correct' => ($o['is_correct'] ?? false) === true];
        }
        if (count(array_filter($options, fn ($o) => $o['is_correct'])) > 1) {
            $this->errors[] = "{$at}: kunci jawaban lebih dari satu";
        }

        return [
            'type' => $type,
            'arabic' => trim($arabic),
            'body' => trim($body),
            'options' => $options,
            'confidence' => round((float) $confidence, 2),
            'notes' => trim($notes),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $allowed
     */
    private function rejectUnknown(array $data, array $allowed, string $at): void
    {
        foreach (array_diff(array_keys($data), $allowed) as $key) {
            $this->errors[] = "{$at}: field tidak dikenal \"".mb_substr((string) $key, 0, 40).'"';
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private function string(array $data, string $key, string $at, int $max, bool $required): string
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            if ($required) {
                $this->errors[] = "{$at}: \"{$key}\" wajib ada";
            }

            return '';
        }
        if (! is_string($data[$key])) {
            $this->errors[] = "{$at}: \"{$key}\" harus teks";

            return '';
        }
        if (mb_strlen($data[$key]) > $max) {
            $this->errors[] = "{$at}: \"{$key}\" lebih dari {$max} karakter";

            return '';
        }

        return $data[$key];
    }
}
