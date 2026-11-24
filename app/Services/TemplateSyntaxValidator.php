<?php

namespace App\Services;

use App\Models\NotificationTemplate;

class TemplateSyntaxValidator
{
    /**
     * التحقق الشامل من صحة بناء القالب وصلاحية المتغيرات وتنسيقات الرسالة
     */
    public function validate(NotificationTemplate $template, string $body, ?string $title = null): array
    {
        $availablePlaceholders = $template->available_placeholders ?? [];
        $requiredPlaceholders = $template->required_placeholders ?? [];

        return $this->validateContent($body, $availablePlaceholders, $requiredPlaceholders, $title);
    }

    /**
     * فحص النص والمتغيرات المتاحة والمطلوبة
     */
    public function validateContent(
        string $body,
        array $availablePlaceholders,
        array $requiredPlaceholders = [],
        ?string $title = null
    ): array {
        $errors = [];
        $warnings = [];

        $trimmedBody = trim($body);

        // 1. فحص طول النص
        if (mb_strlen($trimmedBody) < 10) {
            $errors[] = 'نص القالب قصير جداً، يجب ألا يقل عن 10 أحرف لضمان وضوح الرسالة.';
        }

        if (mb_strlen($trimmedBody) > 3000) {
            $errors[] = 'نص القالب يتجاوز الحد الأقصى المسموح به (3000 حرف).';
        }

        // 2. فحص الأمان ومنع حقن أكواد HTML أو سكريبتات ضارة
        if (preg_match('/<script\b[^>]*>(.*?)<\/script>/is', $trimmedBody) || preg_match('/<iframe\b[^>]*>/is', $trimmedBody)) {
            $errors[] = 'يحتوي النص على وسوم برمجية محظورة لأسباب أمنية.';
        }

        // 3. فحص توازن الأقواس الحاصرة { و }
        $openBracesCount = substr_count($trimmedBody, '{');
        $closeBracesCount = substr_count($trimmedBody, '}');

        if ($openBracesCount !== $closeBracesCount) {
            $errors[] = "أقواس المتغيرات غير متوازنة في النص: يوجد ({$openBracesCount}) قوس فتح '{' مقابل ({$closeBracesCount}) قوس إغلاق '}'.";
        }

        // فحص الأقواس المتداخلة مثل {user_{name}}
        if (preg_match('/\{[^{}]*\{|\}[^{}]*\}/', $trimmedBody)) {
            $errors[] = 'يوجد تداخل غير صالح في أقواس المتغيرات (لا يمكن فتح قوس داخل قوس آخر).';
        }

        // فحص الأقواس الفارغة {} أو التي تحتوي مسافات فقط
        if (preg_match('/\{\s*\}/', $trimmedBody)) {
            $errors[] = 'يوجد متغير فارغ بدون اسم داخل الأقواس {}.';
        }

        // 4. استخراج كافة المتغيرات المكتوبة بصيغة {placeholder_key}
        preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $trimmedBody, $matches);
        $detectedPlaceholders = array_values(array_unique($matches[1] ?? []));

        // فحص إذا كان هناك أقواس تحتوي أحرف غير صالحة (رموز خاصة أو مسافات)
        preg_match_all('/\{([^}]+)\}/', $trimmedBody, $rawMatches);
        $rawTokens = $rawMatches[1] ?? [];
        foreach ($rawTokens as $rawToken) {
            $cleaned = trim($rawToken);
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $cleaned)) {
                $errors[] = "اسم المتغير '{{$cleaned}}' غير صالح. يجب أن يتكون من أحرف إنجليزية وأرقام وشرطة سفلية (_) فقط وبدون مسافات.";
            }
        }

        // 5. استخراج قائمة المفاتيح المسموح بها من مصفوفة availablePlaceholders
        $allowedKeys = [];
        foreach ($availablePlaceholders as $item) {
            $rawKey = '';
            if (is_array($item)) {
                $rawKey = $item['key'] ?? $item['tag'] ?? '';
            } elseif (is_string($item)) {
                $rawKey = $item;
            }
            $cleanKey = trim((string)$rawKey, "{} \t\n\r\0\x0B");
            if ($cleanKey !== '') {
                $allowedKeys[] = $cleanKey;
            }
        }
        $allowedKeys = array_values(array_unique($allowedKeys));

        // فحص المتغيرات المجهولة (غير المسموح بها في هذا القالب)
        $unknownPlaceholders = [];
        foreach ($detectedPlaceholders as $detected) {
            if (!in_array($detected, $allowedKeys)) {
                $unknownPlaceholders[] = $detected;
                $errors[] = "المتغير '{{$detected}}' غير مسموح به في هذا القالب. يمكنك فقط استخدام المتغيرات المدرجة في قائمة المتغيرات المتاحة.";
            }
        }

        // 6. فحص المتغيرات الإلزامية (Required Placeholders)
        $missingRequired = [];
        $requiredKeys = [];
        foreach ($requiredPlaceholders as $req) {
            $rawReq = '';
            if (is_array($req)) {
                $rawReq = $req['key'] ?? $req['tag'] ?? '';
            } elseif (is_string($req)) {
                $rawReq = $req;
            }
            $cleanReq = trim((string)$rawReq, "{} \t\n\r\0\x0B");
            if ($cleanReq !== '') {
                $requiredKeys[] = $cleanReq;
            }
        }

        foreach ($requiredKeys as $requiredKey) {
            if (!in_array($requiredKey, $detectedPlaceholders)) {
                $missingRequired[] = $requiredKey;
                $errors[] = "المتغير الإلزامي '{{$requiredKey}}' مفقود من نص القالب. يجب تضمينه لضمان وصول المعلومات الأساسية.";
            }
        }

        // 7. تحذيرات تنسيق الواتساب الذكية (تنبيهات غير مانعة للحفظ)
        // فحص النجوم الفردية (تنسيق Bold)
        $starCount = substr_count($trimmedBody, '*');
        if ($starCount % 2 !== 0) {
            $warnings[] = "تنبيه: عدد رموز النجمة (*) في الرسالة فردي ({$starCount}). قد لا يظهر الخط العريض بشكل صحيح في واتساب.";
        }

        // فحص الشَرطات السفلية الفردية (تنسيق Italic)
        // نقوم باستبعاد الشرطات الموجودة داخل المتغيرات {foo_bar}
        $bodyWithoutPlaceholders = preg_replace('/\{[a-zA-Z0-9_]+\}/', '', $trimmedBody);
        $underscoreCount = substr_count($bodyWithoutPlaceholders, '_');
        if ($underscoreCount % 2 !== 0) {
            $warnings[] = "تنبيه: عدد رموز الشرطة السفلية (_) في الرسالة فردي ({$underscoreCount}). قد لا يظهر الخط المائل بشكل صحيح في واتساب.";
        }

        // فحص علامة الشطب (~)
        $tildeCount = substr_count($trimmedBody, '~');
        if ($tildeCount % 2 !== 0) {
            $warnings[] = "تنبيه: عدد رموز الشطب (~) فردي ({$tildeCount}) في الرسالة.";
        }

        // 8. فحص العنوان إن وجد
        if ($title !== null) {
            preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $title, $titleMatches);
            $titleDetected = array_values(array_unique($titleMatches[1] ?? []));
            foreach ($titleDetected as $tTag) {
                if (!in_array($tTag, $allowedKeys)) {
                    $errors[] = "العنوان يحتوي على متغير غير مصرح به: '{{$tTag}}'.";
                }
            }
        }

        return [
            'is_valid' => empty($errors),
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'detected_placeholders' => $detectedPlaceholders,
            'unknown_placeholders' => $unknownPlaceholders,
            'missing_required' => $missingRequired,
        ];
    }
}
