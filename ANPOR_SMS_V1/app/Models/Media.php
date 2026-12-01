<?php

namespace App\Models;

use App\Models\Concerns\HasActiveStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class Media extends Model
{
    use HasActiveStatus;

    protected $table = 'media';

    protected $fillable = [
        'uuid',
        'name',
        'type',
        'mime_type',
        'disk',
        'file_path',
        'file_size',
        'duration_seconds',
        'width',
        'height',
        'start_date',
        'expiry_date',
        'tags',
        'category',
        'description',
        'trim_start',
        'trim_end',
        'studio_data',
        'status',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'expiry_date' => 'date',
            'studio_data' => 'array',
            'trim_start' => 'float',
            'trim_end' => 'float',
        ];
    }

    public function isTrimmed(): bool
    {
        return $this->trim_start !== null && $this->trim_end !== null && $this->trim_end > $this->trim_start;
    }

    public function effectiveDuration(): ?float
    {
        if ($this->isTrimmed()) {
            return round($this->trim_end - $this->trim_start, 2);
        }

        return $this->duration_seconds ? (float) $this->duration_seconds : null;
    }

    public function formattedDuration(): string
    {
        $duration = $this->effectiveDuration();
        if ($duration === null) {
            return '—';
        }

        $totalSec = (int) round($duration);
        $min = floor($totalSec / 60);
        $sec = $totalSec % 60;

        return sprintf('%02d:%02d', $min, $sec);
    }

    /**
     * Studio composition the TV and library preview must reproduce.
     *
     * @return array<string, mixed>
     */
    public function studioPayload(): array
    {
        $studio = is_array($this->studio_data) ? $this->studio_data : [];
        $layers = [];
        foreach ($studio['layers'] ?? [] as $layer) {
            if (is_array($layer)) {
                $layers[] = $layer;
            }
        }

        $imageAdjust = is_array($studio['imageAdjust'] ?? null) ? $studio['imageAdjust'] : null;
        if (is_array($imageAdjust)) {
            // The cropped bitmap is already stored on the image file. Keeping the
            // data URL here would put tens of megabytes into every TV content poll.
            unset($imageAdjust['croppedData']);
        }

        return [
            'aspectRatio' => $studio['aspectRatio'] ?? null,
            'fitMode' => $studio['fitMode'] ?? null,
            'crop' => is_array($studio['crop'] ?? null) ? $studio['crop'] : null,
            'imageAdjust' => $imageAdjust,
            'videoAdjust' => is_array($studio['videoAdjust'] ?? null) ? $studio['videoAdjust'] : null,
            'videoAnimation' => $studio['videoAnimation'] ?? null,
            'animationDuration' => $studio['animationDuration'] ?? null,
            'layers' => $layers,
            'trimStart' => $this->trim_start,
            'trimEnd' => $this->trim_end,
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function playlistItems(): HasMany
    {
        return $this->hasMany(PlaylistItem::class);
    }

    public function isImage(): bool
    {
        return $this->type === 'image';
    }

    public function isVideo(): bool
    {
        return $this->type === 'video';
    }

    public function playbackUrl(): string
    {
        $version = $this->updated_at?->timestamp;
        $static = $this->publicStorageUrl($this->file_path, $version);
        if ($static !== null) {
            return $static;
        }

        return URL::route('tv.media', ['medium' => $this->uuid, 'v' => $version], false);
    }

    /**
     * Small image used in lists. Falls back to the full file when a thumb cannot be made.
     */
    public function previewUrl(): string
    {
        if ($this->isImage()) {
            $thumb = $this->imageThumbUrl();
            if ($thumb !== null) {
                return $thumb;
            }
        }

        return $this->playbackUrl();
    }

    private function imageThumbUrl(): ?string
    {
        if (! $this->isImage() || ! $this->file_path || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $relative = 'media/thumbs/'.$this->id.'-'.($this->updated_at?->timestamp ?? '0').'.jpg';
        $disk = Storage::disk('public');

        if (! $disk->exists($relative)) {
            $source = $disk->path($this->file_path);
            if (! is_file($source)) {
                return null;
            }

            $raw = @file_get_contents($source);
            $image = $raw !== false ? @imagecreatefromstring($raw) : false;
            if ($image === false) {
                return null;
            }

            $width = imagesx($image);
            $height = imagesy($image);
            $max = 320;
            $scale = min($max / max($width, 1), $max / max($height, 1), 1);
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $scaled = imagescale($image, $targetWidth, $targetHeight);
            imagedestroy($image);
            if ($scaled === false) {
                return null;
            }

            ob_start();
            imagejpeg($scaled, null, 72);
            $jpeg = ob_get_clean();
            imagedestroy($scaled);
            if (! is_string($jpeg) || $jpeg === '') {
                return null;
            }

            $disk->put($relative, $jpeg);
        }

        return $this->publicStorageUrl($relative, null);
    }

    private function publicStorageUrl(?string $path, ?int $version): ?string
    {
        if (($this->disk ?: 'public') !== 'public' || ! $path) {
            return null;
        }

        $relative = 'storage/'.ltrim(str_replace('\\', '/', $path), '/');
        if (! is_file(public_path($relative))) {
            return null;
        }

        return '/'.$relative.($version ? '?v='.$version : '');
    }

    public function formattedSize(): string
    {
        $bytes = (int) $this->file_size;
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return $bytes.' B';
    }
}
