<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{{ $title ?? 'تنبيه تجديد اشتراك' }}</title>
</head>
<body style="margin:0; padding:0; background-color:#0f172a; font-family: 'Segoe UI', Tahoma, Arial, sans-serif; color:#e2e8f0; direction:rtl;">
  @php
    $accent = match($urgencyValue ?? 'warning') {
      'overdue' => '#ef4444',
      'critical' => '#f97316',
      'warning' => '#f59e0b',
      default => '#10b981',
    };
    $badgeBg = match($urgencyValue ?? 'warning') {
      'overdue' => 'rgba(239,68,68,0.16)',
      'critical' => 'rgba(249,115,22,0.16)',
      'warning' => 'rgba(245,158,11,0.16)',
      default => 'rgba(16,185,129,0.16)',
    };
  @endphp

  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#0f172a; padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="620" cellspacing="0" cellpadding="0" style="max-width:620px; width:100%; background-color:#1e293b; border:1px solid rgba(255,255,255,0.1); border-radius:16px; overflow:hidden; box-shadow:0 12px 32px rgba(0,0,0,0.35);">

          <!-- Top Accent Bar -->
          <tr>
            <td style="height:6px; background-color:{{ $accent }};"></td>
          </tr>

          <!-- Header -->
          <tr>
            <td style="padding:24px 28px 16px 28px; border-bottom:1px solid rgba(255,255,255,0.08);">
              @if(!empty($isTest))
                <div style="display:inline-block; margin-bottom:10px; padding:4px 10px; border-radius:999px; background-color:rgba(56,189,248,0.15); color:#38bdf8; font-size:12px; font-weight:700;">
                  🧪 تنبيه تجريبي (Test Alert)
                </div>
              @endif
              <div style="font-size:13px; color:#94a3b8; margin-bottom:6px;">
                {{ $agencyName ?? config('app.name', 'OMS') }} — نظام متابعة الاشتراكات والتجديدات
              </div>
              <h1 style="margin:0; font-size:20px; line-height:1.4; color:#f8fafc; font-weight:800;">
                {{ $title }}
              </h1>
            </td>
          </tr>

          <!-- Urgency & Remaining Pill + Body -->
          <tr>
            <td style="padding:22px 28px;">
              <div style="display:inline-block; padding:6px 14px; border-radius:999px; background-color:{{ $badgeBg }}; border:1px solid {{ $accent }}; color:{{ $accent }}; font-size:13px; font-weight:700; margin-bottom:16px;">
                {{ $urgencyLabel }} — {{ $remainingText }}
              </div>

              <div style="font-size:15px; line-height:1.75; color:#cbd5e1; white-space:pre-line; margin-bottom:22px;">
                {{ $body }}
              </div>

              <!-- Subscription Details Table -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#0f172a; border:1px solid rgba(255,255,255,0.08); border-radius:12px; overflow:hidden;">
                <tr>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#94a3b8; font-size:13px; width:40%;">الاشتراك / الخدمة</td>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#f8fafc; font-size:14px; font-weight:700;">{{ $subscription->name }}</td>
                </tr>
                <tr>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#94a3b8; font-size:13px;">المزود</td>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#e2e8f0; font-size:14px;">{{ $subscription->provider_name }}</td>
                </tr>
                @if(!empty($subscription->domain_or_identifier))
                <tr>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#94a3b8; font-size:13px;">النطاق / المعرف</td>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#38bdf8; font-size:14px; direction:ltr; text-align:right;">{{ $subscription->domain_or_identifier }}</td>
                </tr>
                @endif
                <tr>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#94a3b8; font-size:13px;">التكلفة المتوقعة</td>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#34d399; font-size:14px; font-weight:700;">{{ number_format((float) $subscription->amount, 2) }} {{ $subscription->currency }}</td>
                </tr>
                <tr>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:#94a3b8; font-size:13px;">تاريخ الانتهاء القادم</td>
                  <td style="padding:11px 16px; border-bottom:1px solid rgba(255,255,255,0.06); color:{{ $accent }}; font-size:14px; font-weight:700;">{{ $subscription->next_expiry_date?->format('Y-m-d') }}</td>
                </tr>
                <tr>
                  <td style="padding:11px 16px; color:#94a3b8; font-size:13px;">التجديد التلقائي</td>
                  <td style="padding:11px 16px; color:#e2e8f0; font-size:14px;">{{ $subscription->auto_renew ? 'مفعل لدى المزود' : 'يدوي (يتطلب تدخل الفريق)' }}</td>
                </tr>
              </table>

              <!-- Action Buttons -->
              <table role="presentation" cellspacing="0" cellpadding="0" style="margin-top:24px;">
                <tr>
                  <td style="padding-left:10px;">
                    <a href="{{ $actionUrl }}" style="display:inline-block; padding:12px 22px; background-color:#10b981; color:#ffffff; text-decoration:none; border-radius:10px; font-size:14px; font-weight:700;">
                      عرض الاشتراك وتسجيل التجديد
                    </a>
                  </td>
                  @if(!empty($subscription->management_url))
                  <td>
                    <a href="{{ $subscription->management_url }}" style="display:inline-block; padding:12px 18px; background-color:rgba(255,255,255,0.08); border:1px solid rgba(255,255,255,0.16); color:#e2e8f0; text-decoration:none; border-radius:10px; font-size:14px; font-weight:600;">
                      لوحة تحكم المزود ↗
                    </a>
                  </td>
                  @endif
                </tr>
              </table>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style="padding:16px 28px; background-color:#0f172a; border-top:1px solid rgba(255,255,255,0.06); color:#64748b; font-size:12px;">
              تم إرسال هذا التنبيه تلقائياً بواسطة موديول متابعة الاشتراكات لمنع توقف الخدمات المفاجئ.
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
