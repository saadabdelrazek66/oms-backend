<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePresenceCheck extends Model
{
    public const MAX_FAILED_ATTEMPTS = 5;

    protected $table = 'attendance_presence_checks';

    protected $fillable = [
        'attendance_record_id',
        'user_id',
        'challenge_code',
        'dispatched_at',
        'expires_at',
        'responded_at',
        'webauthn_verified',
        'response_ip',
        'status',
        'failed_attempts',
        'challenge_payload',
    ];

    protected $hidden = [
        'challenge_code',
        'challenge_payload',
    ];

    protected $appends = [
        'challenge_svg_data_uri',
        'max_attempts',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
        'webauthn_verified' => 'boolean',
        'status' => PresenceCheckStatus::class,
        'failed_attempts' => 'integer',
        'challenge_payload' => 'array',
    ];

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getMaxAttemptsAttribute(): int
    {
        return self::MAX_FAILED_ATTEMPTS;
    }

    public function getChallengeSvgDataUriAttribute(): ?string
    {
        $statusVal = $this->status instanceof PresenceCheckStatus
            ? $this->status->value
            : (string) $this->status;

        if ($statusVal !== PresenceCheckStatus::PENDING->value || !$this->challenge_code) {
            return null;
        }

        return self::buildChallengeSvgDataUri((string) $this->challenge_code);
    }

    /**
     * Render the visual human verification challenge as an isolated SVG data URI
     * with jittered glyph placement and decoy lines so plaintext DOM scraping fails.
     */
    public static function buildChallengeSvgDataUri(string $code): string
    {
        $chars = str_split(strtoupper(trim($code)));
        $count = max(1, count($chars));
        $width = 220;
        $height = 68;
        $stepX = (int) floor(($width - 36) / $count);

        $noise = '';
        for ($i = 0; $i < 4; $i++) {
            $x1 = random_int(4, 50);
            $y1 = random_int(8, $height - 8);
            $x2 = random_int($width - 50, $width - 4);
            $y2 = random_int(8, $height - 8);
            $cx = random_int(60, $width - 60);
            $cy = random_int(4, $height - 4);
            $stroke = ['#38bdf8', '#f59e0b', '#a855f7', '#64748b'][$i % 4];
            $noise .= sprintf(
                '<path d="M%d,%d Q%d,%d %d,%d" fill="none" stroke="%s" stroke-width="1.35" opacity="0.42"/>',
                $x1,
                $y1,
                $cx,
                $cy,
                $x2,
                $y2,
                $stroke
            );
        }

        for ($d = 0; $d < 16; $d++) {
            $noise .= sprintf(
                '<circle cx="%d" cy="%d" r="1.2" fill="#94a3b8" opacity="0.35"/>',
                random_int(6, $width - 6),
                random_int(6, $height - 6)
            );
        }

        $glyphs = '';
        $palette = ['#f8fafc', '#fde68a', '#bae6fd', '#fbcfe8', '#bbf7d0'];
        foreach ($chars as $index => $char) {
            $safeChar = htmlspecialchars($char, ENT_QUOTES, 'UTF-8');
            $x = 22 + ($index * $stepX) + random_int(-3, 3);
            $y = 43 + random_int(-6, 6);
            $angle = random_int(-14, 14);
            $color = $palette[($index + random_int(0, 4)) % count($palette)];
            $glyphs .= sprintf(
                '<text x="%d" y="%d" fill="%s" font-family="monospace, sans-serif" font-size="27" font-weight="800" transform="rotate(%d %d %d)">%s</text>',
                $x,
                $y,
                $color,
                $angle,
                $x + 6,
                $y - 8,
                $safeChar
            );
        }

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">'
            . '<rect width="100%%" height="100%%" rx="10" fill="#0f172a" stroke="#334155" stroke-width="1.5"/>'
            . '%s%s</svg>',
            $width,
            $height,
            $width,
            $height,
            $noise,
            $glyphs
        );

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
