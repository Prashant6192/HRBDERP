<?php

declare(strict_types=1);

namespace App\Domain\Packing\Enums;

/** One piece of a packing's proof. */
enum EvidenceKind: string
{
    case Video = 'video';
    case OpenPhoto = 'open_photo';
    case SealedPhoto = 'sealed_photo';
    case LabelPhoto = 'label_photo';

    public function label(): string
    {
        return match ($this) {
            self::Video => 'Packing video',
            self::OpenPhoto => 'Open parcel',
            self::SealedPhoto => 'Sealed parcel',
            self::LabelPhoto => 'Shipping label',
        };
    }

    public function extension(): string
    {
        return $this === self::Video ? 'mp4' : 'jpg';
    }

    public function mime(): string
    {
        return $this === self::Video ? 'video/mp4' : 'image/jpeg';
    }
}
