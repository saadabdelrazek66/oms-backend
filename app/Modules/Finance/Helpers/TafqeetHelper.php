<?php

namespace App\Modules\Finance\Helpers;

class TafqeetHelper
{
    private static array $ones = [
        0 => '',
        1 => 'واحد',
        2 => 'اثنان',
        3 => 'ثلاثة',
        4 => 'أربعة',
        5 => 'خمسة',
        6 => 'ستة',
        7 => 'سبعة',
        8 => 'ثمانية',
        9 => 'تسعة',
        10 => 'عشرة',
        11 => 'أحد عشر',
        12 => 'اثنا عشر',
        13 => 'ثلاثة عشر',
        14 => 'أربعة عشر',
        15 => 'خمسة عشر',
        16 => 'ستة عشر',
        17 => 'سبعة عشر',
        18 => 'ثمانية عشر',
        19 => 'تسعة عشر',
    ];

    private static array $tens = [
        2 => 'عشرون',
        3 => 'ثلاثون',
        4 => 'أربعون',
        5 => 'خمسون',
        6 => 'ستون',
        7 => 'سبعون',
        8 => 'ثمانون',
        9 => 'تسعون',
    ];

    private static array $hundreds = [
        0 => '',
        1 => 'مائة',
        2 => 'مئتان',
        3 => 'ثلاثمائة',
        4 => 'أربعمائة',
        5 => 'خمسمائة',
        6 => 'ستمائة',
        7 => 'سبعمائة',
        8 => 'ثمانمائة',
        9 => 'تسعمائة',
    ];

    /**
     * تحويل المبلغ المالي إلى نص عربي مفقط رسمي
     */
    public static function inWords(float|int|string $amount, string $currency = 'EGP'): string
    {
        $amount = (float) $amount;
        if ($amount == 0) {
            return 'فقط صفر ' . self::getCurrencyName($currency) . ' لا غير';
        }

        $negative = $amount < 0;
        $amount = abs($amount);

        $integerPart = (int) floor($amount);
        $fractionPart = (int) round(($amount - $integerPart) * 100);

        $words = self::convertNumber($integerPart);
        $currencyName = self::getCurrencyName($currency, $integerPart);

        $result = $words ? ($words . ' ' . $currencyName) : '';

        if ($fractionPart > 0) {
            $fractionWords = self::convertNumber($fractionPart);
            $subCurrencyName = self::getSubCurrencyName($currency, $fractionPart);
            if ($result) {
                $result .= ' و' . $fractionWords . ' ' . $subCurrencyName;
            } else {
                $result = $fractionWords . ' ' . $subCurrencyName;
            }
        }

        return ($negative ? 'سالب ' : '') . 'فقط ' . trim($result) . ' لا غير';
    }

    private static function convertNumber(int $number): string
    {
        if ($number === 0) {
            return '';
        }

        if ($number < 20) {
            return self::$ones[$number];
        }

        if ($number < 100) {
            $ten = (int) floor($number / 10);
            $one = $number % 10;
            if ($one === 0) {
                return self::$tens[$ten];
            }
            return self::$ones[$one] . ' و' . self::$tens[$ten];
        }

        if ($number < 1000) {
            $hundred = (int) floor($number / 100);
            $remainder = $number % 100;
            $res = self::$hundreds[$hundred];
            if ($remainder > 0) {
                $res .= ' و' . self::convertNumber($remainder);
            }
            return $res;
        }

        if ($number < 1000000) {
            $thousand = (int) floor($number / 1000);
            $remainder = $number % 1000;

            if ($thousand === 1) {
                $thousandStr = 'ألف';
            } elseif ($thousand === 2) {
                $thousandStr = 'ألفان';
            } elseif ($thousand >= 3 && $thousand <= 10) {
                $thousandStr = self::convertNumber($thousand) . ' آلاف';
            } else {
                $thousandStr = self::convertNumber($thousand) . ' ألفاً';
            }

            if ($remainder > 0) {
                $thousandStr .= ' و' . self::convertNumber($remainder);
            }
            return $thousandStr;
        }

        if ($number < 1000000000) {
            $million = (int) floor($number / 1000000);
            $remainder = $number % 1000000;

            if ($million === 1) {
                $millionStr = 'مليون';
            } elseif ($million === 2) {
                $millionStr = 'مليونان';
            } elseif ($million >= 3 && $million <= 10) {
                $millionStr = self::convertNumber($million) . ' ملايين';
            } else {
                $millionStr = self::convertNumber($million) . ' مليوناً';
            }

            if ($remainder > 0) {
                $millionStr .= ' و' . self::convertNumber($remainder);
            }
            return $millionStr;
        }

        return (string) $number;
    }

    private static function getCurrencyName(string $currency, int $count = 1): string
    {
        return match (strtoupper($currency)) {
            'EGP' => ($count >= 3 && $count <= 10) ? 'جنيهات مصرية' : 'جنيه مصري',
            'USD' => ($count >= 3 && $count <= 10) ? 'دولارات أمريكية' : 'دولار أمريكي',
            'SAR' => ($count >= 3 && $count <= 10) ? 'ريالات سعودية' : 'ريال سعودي',
            'AED' => ($count >= 3 && $count <= 10) ? 'دراهم إماراتية' : 'درهم إماراتي',
            'EUR' => 'يورو',
            default => 'جنيه مصري',
        };
    }

    private static function getSubCurrencyName(string $currency, int $count = 1): string
    {
        return match (strtoupper($currency)) {
            'EGP' => ($count >= 3 && $count <= 10) ? 'قروش' : 'قرشاً',
            'USD' => 'سنت',
            'SAR' => 'هللة',
            'AED' => 'فلس',
            'EUR' => 'سنت',
            default => 'قرش',
        };
    }
}
