<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/**
 * How the recording service reaches a camera. RTSP on the local network is
 * the first choice; ONVIF asks the camera for its RTSP address; EZVIZ's
 * cloud is for models with no local stream.
 */
enum CameraProtocol: string
{
    case Rtsp = 'rtsp';
    case Onvif = 'onvif';
    case EzvizCloud = 'ezviz_cloud';

    public function label(): string
    {
        return match ($this) {
            self::Rtsp => 'RTSP on the local network',
            self::Onvif => 'ONVIF (finds the RTSP address itself)',
            self::EzvizCloud => 'EZVIZ cloud (Open Platform key)',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $p) => ['value' => $p->value, 'label' => $p->label()], self::cases());
    }
}
