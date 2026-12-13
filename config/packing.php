<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Camera-verified packing
    |--------------------------------------------------------------------------
    |
    | The evidence (videos and photographs) goes to this disk. On Laravel
    | Cloud, 'files' is the object storage bucket; anywhere else, point it at
    | an S3-compatible bucket. Files are written once and never changed.
    */

    'disk' => env('PACKING_EVIDENCE_DISK', 'files'),

    // A video arrives in pieces of this size, so a long one crosses a slow
    // connection and carries on where it stopped.
    'chunk_bytes' => (int) env('PACKING_CHUNK_BYTES', 8 * 1024 * 1024),

    // The largest single file accepted from a recording service.
    'max_upload_bytes' => (int) env('PACKING_MAX_UPLOAD_BYTES', 2 * 1024 * 1024 * 1024),

    // A packing left open this long (the packer walked away without putting
    // it aside) is closed as abandoned.
    'stale_session_minutes' => (int) env('PACKING_STALE_SESSION_MINUTES', 30),

    // Evidence still not in this long after the seal is marked missing:
    // the parcel then needs a supervisor to let it go.
    'evidence_deadline_hours' => (int) env('PACKING_EVIDENCE_DEADLINE_HOURS', 24),

    // What the recording service is told (see packing-agent/README.md).
    'agent' => [
        // Seconds per segment of the rolling recording. Shorter segments cut
        // clips closer to the moment; 2 s is a good balance.
        'segment_seconds' => (int) env('PACKING_SEGMENT_SECONDS', 2),
        // Hours of rolling recording kept on the PC: long enough to cut a
        // clip after an internet outage of this length.
        'buffer_hours' => (int) env('PACKING_BUFFER_HOURS', 12),
        // Longest clip made from one packing.
        'max_clip_minutes' => (int) env('PACKING_MAX_CLIP_MINUTES', 20),
        // Seconds between the service's calls.
        'heartbeat_seconds' => (int) env('PACKING_HEARTBEAT_SECONDS', 3),
        // copy keeps the camera's own H.264 as it is (light on the PC);
        // h264 re-encodes smaller (heavier on the PC, plays everywhere).
        'video_mode' => env('PACKING_VIDEO_MODE', 'copy'),
        'h264_crf' => (int) env('PACKING_H264_CRF', 28),
        'max_height' => (int) env('PACKING_MAX_HEIGHT', 720),
    ],

    // The visual check. It only ever holds a parcel for a person; it never
    // passes one that the barcodes did not.
    'ai' => [
        // Below this, the check's own answer is not trusted: a person looks.
        'min_confidence' => (float) env('PACKING_AI_MIN_CONFIDENCE', 0.80),
    ],
];
