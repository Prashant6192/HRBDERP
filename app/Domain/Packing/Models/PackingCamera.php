<?php

declare(strict_types=1);

namespace App\Domain\Packing\Models;

use App\Domain\Audit\Concerns\RecordsAuditTrail;
use App\Domain\Packing\Enums\CameraHealth;
use App\Domain\Packing\Enums\CameraProtocol;
use App\Domain\Packing\Enums\CameraRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One camera over a packing table. The password (EZVIZ's verification code)
 * and the cloud secret are encrypted with the application key, never shown
 * back on a screen, and handed only to the recording service that records
 * this camera.
 *
 * @property int $id
 * @property int $station_id
 * @property string $name
 * @property CameraRole $role
 * @property string|null $model
 * @property CameraProtocol $protocol
 * @property string|null $ip_address
 * @property int $rtsp_port
 * @property int|null $onvif_port
 * @property string $stream_path
 * @property string $username
 * @property string|null $password
 * @property string|null $serial_number
 * @property int $channel_no
 * @property string|null $cloud_app_key
 * @property string|null $cloud_app_secret
 * @property bool $record_audio
 * @property array{x: float, y: float, w: float, h: float}|null $parcel_area
 * @property bool $is_active
 * @property CameraHealth $health
 * @property Carbon|null $health_at
 * @property Carbon|null $last_frame_at
 */
class PackingCamera extends Model
{
    use RecordsAuditTrail;

    protected $fillable = [
        'station_id', 'name', 'role', 'model', 'protocol', 'ip_address', 'rtsp_port', 'onvif_port', 'stream_path',
        'username', 'password', 'serial_number', 'channel_no', 'cloud_app_key', 'cloud_app_secret', 'record_audio',
        'parcel_area', 'is_active', 'health', 'health_at', 'last_frame_at', 'last_error', 'resolution', 'fps', 'codec',
    ];

    protected $hidden = ['password', 'cloud_app_secret'];

    /** Secrets never go into the audit trail, even encrypted. */
    protected array $auditExclude = ['password', 'cloud_app_secret', 'health', 'health_at', 'last_frame_at', 'last_error', 'resolution', 'fps', 'codec'];

    protected function casts(): array
    {
        return [
            'role' => CameraRole::class,
            'protocol' => CameraProtocol::class,
            'password' => 'encrypted',
            'cloud_app_secret' => 'encrypted',
            'record_audio' => 'boolean',
            'is_active' => 'boolean',
            'parcel_area' => 'array',
            'health' => CameraHealth::class,
            'health_at' => 'datetime',
            'last_frame_at' => 'datetime',
            'rtsp_port' => 'integer',
            'onvif_port' => 'integer',
            'channel_no' => 'integer',
        ];
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(PackingStation::class, 'station_id');
    }

    /**
     * The health as last reported, or offline when the report is stale:
     * a recording service that stopped calling cannot say its camera died.
     */
    public function currentHealth(): CameraHealth
    {
        if ($this->health_at === null) {
            return CameraHealth::Unknown;
        }

        return $this->health_at->lt(now()->subSeconds(45)) ? CameraHealth::Offline : $this->health;
    }

    /** The RTSP address with the password in it, for the recording service only. */
    public function rtspUrl(): ?string
    {
        if ($this->protocol !== CameraProtocol::Rtsp || blank($this->ip_address)) {
            return null;
        }

        $auth = $this->username !== '' ? rawurlencode($this->username).($this->password ? ':'.rawurlencode((string) $this->password) : '').'@' : '';
        $path = '/'.ltrim($this->stream_path, '/');

        return "rtsp://{$auth}{$this->ip_address}:{$this->rtsp_port}{$path}";
    }

    /** The same address with the password hidden, to show on a screen. */
    public function maskedUrl(): ?string
    {
        return match ($this->protocol) {
            CameraProtocol::Rtsp => blank($this->ip_address) ? null : "rtsp://{$this->username}:••••@{$this->ip_address}:{$this->rtsp_port}/".ltrim($this->stream_path, '/'),
            CameraProtocol::Onvif => blank($this->ip_address) ? null : "onvif://{$this->username}:••••@{$this->ip_address}:".($this->onvif_port ?? 80),
            CameraProtocol::EzvizCloud => $this->serial_number ? "ezviz://{$this->serial_number}/{$this->channel_no}" : null,
        };
    }
}
