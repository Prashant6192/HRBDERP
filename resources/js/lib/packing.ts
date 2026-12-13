/**
 * Shared bits for the camera-verified packing screens: the badge colour for
 * a verdict, readable durations and sizes, the station chosen on this
 * computer, and the warning sounds at the packing table.
 */

export type Tone = 'info' | 'success' | 'warning' | 'danger' | 'neutral';

export type BadgeVariant =
    | 'success'
    | 'warning'
    | 'destructive'
    | 'muted'
    | 'info';

export function badgeFor(tone: string | null | undefined): BadgeVariant {
    switch (tone) {
        case 'success':
            return 'success';
        case 'warning':
            return 'warning';
        case 'danger':
            return 'destructive';
        case 'info':
            return 'info';
        default:
            return 'muted';
    }
}

export function healthVariant(health: string | null | undefined): BadgeVariant {
    switch (health) {
        case 'online':
            return 'success';
        case 'stalled':
            return 'warning';
        case 'offline':
            return 'destructive';
        default:
            return 'muted';
    }
}

export function duration(seconds: number | null | undefined): string {
    if (seconds === null || seconds === undefined) {
        return '—';
    }

    const s = Math.max(0, Math.round(seconds));

    if (s < 60) {
        return `${s}s`;
    }

    const m = Math.floor(s / 60);

    return m < 60
        ? `${m}m ${String(s % 60).padStart(2, '0')}s`
        : `${Math.floor(m / 60)}h ${m % 60}m`;
}

export function bytes(n: number | null | undefined): string {
    if (!n) {
        return '—';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let v = n;
    let i = 0;

    while (v >= 1024 && i < units.length - 1) {
        v /= 1024;
        i++;
    }

    return `${v.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

export function when(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    return new Date(iso).toLocaleString('en-IN', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

const STATION_KEY = 'packing.station';

/** The packing table this computer stands at, remembered per browser. */
export function savedStation(): number | null {
    try {
        const v = window.localStorage.getItem(STATION_KEY);

        return v ? Number(v) || null : null;
    } catch {
        return null;
    }
}

export function saveStation(id: number | null): void {
    try {
        if (id === null) {
            window.localStorage.removeItem(STATION_KEY);
        } else {
            window.localStorage.setItem(STATION_KEY, String(id));
        }
    } catch {
        // Private windows may refuse storage; the picker just asks again.
    }
}

let audio: AudioContext | null = null;

/**
 * A short tone the packer hears without looking at the screen: one high
 * beep for right, a low double buzz for wrong.
 */
export function beep(kind: 'ok' | 'wrong' | 'done'): void {
    try {
        audio ??= new AudioContext();
        const ctx = audio;
        const plan: [number, number, number][] =
            kind === 'ok'
                ? [[1320, 0, 0.08]]
                : kind === 'done'
                  ? [
                        [880, 0, 0.1],
                        [1320, 0.12, 0.16],
                    ]
                  : [
                        [180, 0, 0.22],
                        [180, 0.3, 0.32],
                    ];

        plan.forEach(([freq, start, length]) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.type = kind === 'wrong' ? 'square' : 'sine';
            osc.frequency.value = freq;
            gain.gain.value = kind === 'wrong' ? 0.25 : 0.15;
            osc.connect(gain).connect(ctx.destination);
            osc.start(ctx.currentTime + start);
            osc.stop(ctx.currentTime + start + length);
        });
    } catch {
        // No sound card or autoplay blocked: the screen still flashes.
    }
}

export const EVENT_LABELS: Record<string, string> = {
    opened: 'Label scanned, recording linked',
    product_ok: 'Product scanned',
    all_in: 'Everything in',
    excess: 'Extra piece scanned',
    not_product: 'Not a product barcode',
    wrong_product: 'Wrong product scanned',
    by_eye: 'Checked by eye',
    seal_refused: 'Sealing refused',
    label_mismatch: 'Label did not match',
    sealed: 'Sealed and label scanned',
    abandoned: 'Packing stopped',
    evidence_stored: 'Evidence file stored',
    evidence_closed: 'Evidence closed',
    evidence_overdue: 'Evidence overdue',
    evidence_purged: 'Evidence removed after retention',
    ai_result: 'Visual check result',
    reviewed: 'Reviewed by supervisor',
    override: 'Supervisor let it go',
    disputed: 'Complaint recorded',
    dispute_resolved: 'Complaint settled',
    package_downloaded: 'Evidence downloaded',
};
