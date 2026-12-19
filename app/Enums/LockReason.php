<?php

namespace App\Enums;

enum LockReason: string
{
    case TabHidden = 'tab_hidden';
    case WindowBlur = 'window_blur';
    case FullscreenExit = 'fullscreen_exit';
    case PageHide = 'page_hide';
    case SecondDevice = 'second_device';
    case Manual = 'manual';

    /** Teks log G-09: "Terkunci — tab tersembunyi". */
    public function label(): string
    {
        return match ($this) {
            self::TabHidden => 'tab tersembunyi',
            self::WindowBlur => 'pindah aplikasi',
            self::FullscreenExit => 'keluar layar penuh',
            self::PageHide => 'halaman ditutup',
            self::SecondDevice => 'perangkat lain memakai nama ini',
            self::Manual => 'dikunci pengawas',
        };
    }

    /**
     * Alasan yang boleh dikirim browser (second_device & manual hanya dari server).
     *
     * @return list<string>
     */
    public static function clientReasons(): array
    {
        return [self::TabHidden->value, self::WindowBlur->value, self::FullscreenExit->value, self::PageHide->value];
    }
}
