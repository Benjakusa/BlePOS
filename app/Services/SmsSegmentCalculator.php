<?php

namespace App\Services;

class SmsSegmentCalculator
{
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞ\u{001B}ÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const GSM_EXTENSION = '^{}\\[~]|€';

    public function count(string $message): int
    {
        if ($message === '') {
            return 0;
        }

        $units = 0;
        foreach (mb_str_split($message) as $character) {
            if (str_contains(self::GSM_BASIC, $character)) {
                $units++;
            } elseif (str_contains(self::GSM_EXTENSION, $character)) {
                $units += 2;
            } else {
                $length = (int) (strlen(mb_convert_encoding($message, 'UTF-16BE', 'UTF-8')) / 2);

                return $length <= 70 ? 1 : (int) ceil($length / 67);
            }
        }

        return $units <= 160 ? 1 : (int) ceil($units / 153);
    }
}
