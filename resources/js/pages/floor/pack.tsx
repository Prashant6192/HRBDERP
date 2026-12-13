import { Head, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    OctagonX,
    PackageCheck,
    Video,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Scanner } from '@/components/floor/scanner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { when } from '@/lib/dispatch';
import {
    courierName,
    describeParcel,
    pieceCount,
    postJson,
    type PackCheckRow,
    type Parcel,
} from '@/lib/online-orders';
import { LINE_FORMATS } from '@/lib/barcode';
import { savedStation, saveStation } from '@/lib/packing';
import { cn } from '@/lib/utils';
import { pack as packPage } from '@/routes/floor';
import {
    cancel as cancelRoute,
    open as openRoute,
    scan as scanRoute,
} from '@/routes/floor/pack';
import {
    abandon as abandonSession,
    byEye as byEyeRoute,
    scan as sessionScan,
    start as startSession,
} from '@/routes/floor/pack/sessions';
import { status as stationStatus } from '@/routes/floor/pack/stations';

type Result = 'scanned' | 'already' | 'dispatched' | 'stop';

type Outcome = {
    result: Result;
    message: string;
    shipment?: Parcel;
    code: string;
    /** What happened after "already scanned": cancelled. */
    settled?: string;
};

/** A parcel whose label was scanned and whose products are being proved. */
type Open = {
    parcel: Parcel;
    code: string;
    rows: PackCheckRow[];
    /** item id => pieces proved so far. */
    done: Record<number, number>;
    /** item ids passed by eye, not by barcode. */
    eye: number[];
};

/** The last thing the scanner said about the open parcel. */
type Flash = { tone: 'ok' | 'bad' | 'wait'; title: string; text: string };

/** A camera table this screen can stand at. */
type Station = {
    id: number;
    code: string;
    name: string;
    warehouse_id: number;
    require_evidence: boolean;
    weight_check: boolean;
    records: boolean;
    cameras: { id: number; name: string; health: string }[];
};

type StationLight = {
    agent_online: boolean;
    records: boolean;
    cameras: { id: number; name: string; health: string; label: string }[];
    down: string[];
    blocks: boolean;
};

/**
 * The camera record of the open parcel: started when its label is scanned,
 * told of every scan in order, sealed by the label scan that packs it.
 */
type Session = {
    parcelId: number;
    uuid: Promise<string | null>;
    expectedGrams: number | null;
};

type Counts = {
    to_scan: number;
    scanned: number;
    dispatched: number;
    cancelled: number;
};

/**
 * A short beep for yes, a low double buzz for no: the packer hears the
 * answer without looking up.
 */
function signal(ok: boolean) {
    try {
        const Ctx =
            window.AudioContext ??
            (window as unknown as { webkitAudioContext?: typeof AudioContext })
                .webkitAudioContext;

        if (Ctx) {
            const ctx = new Ctx();
            const tones = ok
                ? [[880, 0, 0.12]]
                : [
                      [220, 0, 0.18],
                      [220, 0.25, 0.18],
                  ];
            tones.forEach(([freq, start, length]) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.frequency.value = freq;
                osc.connect(gain);
                gain.connect(ctx.destination);
                gain.gain.value = 0.15;
                osc.start(ctx.currentTime + start);
                osc.stop(ctx.currentTime + start + length);
            });
        }
    } catch {
        // No sound: the colour still says it.
    }

    navigator.vibrate?.(ok ? 60 : [120, 80, 120]);
}

export default function ScanParcels({
    date,
    is_today,
    counts,
    mine,
    cutoff,
    can_cancel,
    can_pass_by_eye,
    no_barcode,
    parcels,
    barcodes,
    stations = [],
    guarded_stores = [],
}: {
    date: string;
    is_today: boolean;
    counts: Counts;
    mine: Parcel[];
    cutoff: string;
    can_cancel: boolean;
    can_pass_by_eye: boolean;
    /** Products in the day's parcels that have no barcode on file. */
    no_barcode: { id: number; name: string }[];
    /** The day's parcels ready to pack, sent once so a label opens at once. */
    parcels: Parcel[];
    /** Barcode or product code (upper case) => the product's name. */
    barcodes: Record<string, string>;
    /** Camera tables in the stores this person packs for. */
    stations?: Station[];
    /** Stores whose parcels cannot leave without camera evidence. */
    guarded_stores?: number[];
}) {
    const [busy, setBusy] = useState(false);
    const [outcome, setOutcome] = useState<Outcome | null>(null);
    const [recent, setRecent] = useState<Parcel[]>(mine);
    const [n, setN] = useState<Counts>(counts);

    // The camera table this computer stands at, remembered in the browser.
    const [stationId, setStationId] = useState<number | null>(() => {
        const saved = savedStation();

        return stations.some((st) => st.id === saved) ? saved : null;
    });
    const station = stations.find((st) => st.id === stationId) ?? null;
    const stationRef = useRef<Station | null>(station);
    const [light, setLight] = useState<StationLight | null>(null);
    const session = useRef<Session | null>(null);
    // Calls about the open parcel go to the server one after another, so
    // the record keeps the order the packer scanned in.
    const chain = useRef<Promise<unknown>>(Promise.resolve());
    const [grams, setGrams] = useState('');
    const gramsRef = useRef('');

    useEffect(() => {
        stationRef.current = station;
        gramsRef.current = grams;
    }, [station, grams]);

    const chooseStation = (id: number | null) => {
        saveStation(id);
        setStationId(id);
        setLight(null);
    };

    // The table's camera light: green while it records, red when it does not.
    useEffect(() => {
        if (!station) {
            return;
        }

        let alive = true;
        const look = async () => {
            try {
                const r = await fetch(stationStatus(station.id).url, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                if (alive && r.ok) {
                    setLight((await r.json()) as StationLight);
                }
            } catch {
                // Keep the last light; the next look may get through.
            }
        };

        void look();
        const t = window.setInterval(() => void look(), 10_000);

        return () => {
            alive = false;
            window.clearInterval(t);
        };
    }, [station]);

    const goTo = (day: string) =>
        router.get(packPage().url, { date: day }, { preserveScroll: true });
    const shift = (days: number) => {
        const d = new Date(`${date}T00:00:00`);
        d.setDate(d.getDate() + days);
        goTo(
            `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`,
        );
    };

    const [open, setOpen] = useState<Open | null>(null);
    const [flash, setFlash] = useState<Flash | null>(null);
    // What the waiting screen says between parcels: the last one packed,
    // or why a scan was not a label.
    const [note, setNote] = useState<Flash | null>(null);
    // The scanner fires faster than React re-renders: the open parcel is
    // read from here, so two quick scans both count.
    const live = useRef<Open | null>(null);
    // The day's parcels by every code on their label, so a label scan is
    // answered here and now, without a trip to the server.
    const ready = useRef<Map<string, Parcel> | null>(null);

    if (ready.current === null) {
        ready.current = new Map();

        for (const p of parcels) {
            for (const code of [p.awb, p.alt_code, p.order_number]) {
                if (code) {
                    ready.current.set(String(code).toUpperCase(), p);
                }
            }
        }
    }

    const forget = (p: Parcel, back = false) => {
        for (const code of [p.awb, p.alt_code, p.order_number]) {
            if (code && back) {
                ready.current?.set(String(code).toUpperCase(), p);
            } else if (code) {
                ready.current?.delete(String(code).toUpperCase());
            }
        }
    };
    // Parcels shown as packed whose save did not reach the server.
    const [unsaved, setUnsaved] = useState<
        { id: number; ref: string; message: string }[]
    >([]);

    const show = (next: Open | null) => {
        live.current = next;
        setOpen(next);
    };

    /** Queue a call about the open parcel's camera record, in scan order. */
    const report = useCallback(
        (link: Session | null, send: (uuid: string) => Promise<void>) => {
            if (!link) {
                return;
            }

            chain.current = chain.current
                .then(async () => {
                    const uuid = await link.uuid;

                    if (uuid) {
                        await send(uuid);
                    }
                })
                .catch(() => undefined);
        },
        [],
    );

    /**
     * At a camera table, a label scan starts the parcel's recording. If the
     * table refuses (camera down, someone else packing it) the parcel
     * closes again and the screen says why.
     */
    const begin = useCallback((parcel: Parcel, code: string) => {
        const st = stationRef.current;
        setGrams('');

        if (!st) {
            session.current = null;

            return;
        }

        const link: Session = {
            parcelId: parcel.id,
            uuid: Promise.resolve(null),
            expectedGrams: null,
        };
        link.uuid = (async () => {
            const refuse = (text: string) => {
                if (live.current?.parcel.id === parcel.id) {
                    live.current = null;
                    setOpen(null);
                    setFlash(null);
                }

                if (session.current === link) {
                    session.current = null;
                }

                signal(false);
                setNote({ tone: 'bad', title: 'Not started', text });
            };

            for (let attempt = 0; attempt < 3; attempt++) {
                try {
                    const { ok, data } = await postJson<{
                        ok: boolean;
                        session?: string;
                        message?: string;
                        cameras_down?: string[];
                        expected_weight_grams?: number | null;
                    }>(startSession().url, { code, station_id: st.id });

                    if (ok && data.ok && data.session) {
                        link.expectedGrams = data.expected_weight_grams ?? null;

                        return data.session;
                    }

                    refuse(
                        data.message ??
                            'The packing table did not start. Scan the label again.',
                    );

                    return null;
                } catch {
                    await new Promise((r) =>
                        window.setTimeout(r, 1000 * (attempt + 1)),
                    );
                }
            }

            refuse(
                'No connection: the camera recording did not start. Scan the label again when the connection is back.',
            );

            return null;
        })();
        session.current = link;
    }, []);

    /**
     * Enter packs the parcel. The screen says so at once and is ready for
     * the next label; the save goes to the server behind it, tried again
     * if the connection drops. A parcel that could not be saved is listed
     * in red and can be scanned again.
     */
    const finish = useCallback((done: Open, label?: string) => {
        // At a camera table this is the seal: the label scanned on the
        // closed packet, after every product call has reached the server.
        const link =
            session.current?.parcelId === done.parcel.id
                ? session.current
                : null;
        session.current = null;
        const weight = gramsRef.current.trim();
        const parcel: Parcel = {
            ...done.parcel,
            status: 'packed',
            packed_at: new Date().toISOString(),
        };
        const ref = `${parcel.marketplace ?? 'Order'} ${parcel.order_number ?? parcel.awb ?? done.code}`;

        forget(done.parcel);
        show(null);
        setFlash(null);
        setOutcome(null);
        signal(true);
        setNote({
            tone: 'ok',
            title: link ? 'Sealed and recorded' : 'Packed',
            text: `${ref} is on the ${courierName(parcel.courier)} pile.${link ? ' Its video and photos are saved with the order.' : ''} Scan the next label.`,
        });
        setRecent((r) => [parcel, ...r].slice(0, 15));
        setN((c) => ({
            ...c,
            to_scan: Math.max(0, c.to_scan - 1),
            scanned: c.scanned + 1,
        }));

        const undo = (message: string) => {
            forget(done.parcel, true);
            signal(false);
            setRecent((r) => r.filter((p) => p.id !== parcel.id));
            setN((c) => ({
                ...c,
                to_scan: c.to_scan + 1,
                scanned: Math.max(0, c.scanned - 1),
            }));
            setUnsaved((u) => [
                ...u.filter((x) => x.id !== parcel.id),
                { id: parcel.id, ref, message },
            ]);
        };

        const save = async (attempt: number): Promise<void> => {
            try {
                let camera: Record<string, unknown> = {};

                if (link) {
                    await chain.current;
                    const uuid = await link.uuid;

                    if (!uuid) {
                        undo(
                            'The camera recording never started, so it is not packed. Scan its label again.',
                        );

                        return;
                    }

                    camera = {
                        session: uuid,
                        weight_grams: weight === '' ? null : Number(weight),
                    };
                }

                const { ok, data } = await postJson<{
                    ok: boolean;
                    result?: 'scanned' | 'already' | 'dispatched';
                    message: string;
                    shipment?: Parcel;
                }>(scanRoute().url, {
                    code: link && label ? label : done.code,
                    by_eye: done.rows
                        .filter((r) => done.eye.includes(r.item_id))
                        .map((r) => r.full_name),
                    ...camera,
                });

                if (ok && data.ok) {
                    const saved = data.shipment;

                    if (saved) {
                        setRecent((r) =>
                            r.map((p) => (p.id === saved.id ? saved : p)),
                        );
                    }

                    return;
                }

                // The server refused it (cancelled meanwhile, stock short).
                undo(data.message);
            } catch {
                if (attempt < 4) {
                    window.setTimeout(
                        () => void save(attempt + 1),
                        [1500, 4000, 8000, 15000][attempt],
                    );

                    return;
                }

                undo(
                    'No connection: it is not saved as packed. Scan its label again when the connection is back.',
                );
            }
        };

        void save(0);
    }, []);

    /**
     * Count pieces against a row. When nothing is left the parcel waits for
     * Enter (the Packed button): the packer closes the packet, then says so.
     */
    const prove = useCallback(
        (now: Open, row: PackCheckRow, pieces: number, byEye: boolean) => {
            const next: Open = {
                ...now,
                done: {
                    ...now.done,
                    [row.item_id]: Math.min(
                        row.pieces,
                        (now.done[row.item_id] ?? 0) + pieces,
                    ),
                },
                eye:
                    byEye && !now.eye.includes(row.item_id)
                        ? [...now.eye, row.item_id]
                        : now.eye,
            };
            show(next);

            if (
                next.rows.every((r) => (next.done[r.item_id] ?? 0) >= r.pieces)
            ) {
                signal(true);
                setFlash({
                    tone: 'ok',
                    title: 'Everything is in',
                    text: stationRef.current
                        ? 'Close and seal the packet, then scan its shipping label to finish.'
                        : 'Close the packet and press Enter to mark it packed.',
                });

                return;
            }

            signal(true);
            setFlash({
                tone: 'ok',
                title: 'Right product',
                text: `${row.full_name} · ${next.done[row.item_id]} of ${row.pieces}`,
            });
        },
        [],
    );

    /** A scan while a parcel is open is a product going into it. */
    const onProduct = useCallback(
        (now: Open, code: string) => {
            const scanned = code.trim().toUpperCase();
            const isLabel = [
                now.code,
                now.parcel.awb,
                now.parcel.alt_code,
                now.parcel.order_number,
            ]
                .filter(Boolean)
                .some((c) => String(c).toUpperCase() === scanned);

            if (stationRef.current && session.current) {
                const allIn = now.rows.every(
                    (r) => (now.done[r.item_id] ?? 0) >= r.pieces,
                );

                // The shipping label on the sealed packet finishes it.
                if (isLabel && allIn) {
                    const expected = session.current.expectedGrams;

                    if (
                        stationRef.current.weight_check &&
                        expected &&
                        gramsRef.current.trim() === ''
                    ) {
                        signal(false);
                        setFlash({
                            tone: 'bad',
                            title: 'Weigh it first',
                            text: 'Put the parcel on the scale, type the grams and press Enter, then scan the label again.',
                        });

                        return;
                    }

                    finish(now, code);

                    return;
                }

                if (!isLabel) {
                    // Every product scan is checked again on the server and
                    // kept in the parcel's record, the wrong ones too.
                    const link = session.current;
                    report(link, async (uuid) => {
                        const { ok, data } = await postJson<{
                            ok: boolean;
                            result?: string;
                            message?: string;
                        }>(sessionScan(uuid).url, { code });

                        if (
                            ok &&
                            data.ok &&
                            (data.result === 'wrong' ||
                                data.result === 'excess') &&
                            live.current?.parcel.id === link.parcelId
                        ) {
                            signal(false);
                            setFlash({
                                tone: 'bad',
                                title:
                                    data.result === 'wrong'
                                        ? 'Wrong product'
                                        : 'One too many',
                                text: data.message ?? '',
                            });
                        }
                    });
                }
            }
            const row =
                now.rows.find(
                    (r) =>
                        r.codes[scanned] !== undefined &&
                        (now.done[r.item_id] ?? 0) < r.pieces,
                ) ?? now.rows.find((r) => r.codes[scanned] !== undefined);

            if (row && (now.done[row.item_id] ?? 0) < row.pieces) {
                prove(now, row, row.codes[scanned], false);

                return;
            }

            if (
                row &&
                now.rows.every((r) => (now.done[r.item_id] ?? 0) >= r.pieces)
            ) {
                setFlash({
                    tone: 'ok',
                    title: 'Everything is in',
                    text: stationRef.current
                        ? 'Nothing more goes in this parcel. Seal it, then scan its shipping label.'
                        : 'Nothing more goes in this parcel. Press Enter to mark it packed.',
                });

                return;
            }

            if (row) {
                signal(false);
                setFlash({
                    tone: 'bad',
                    title: 'One too many',
                    text: `${row.full_name} is already in: this parcel takes ${row.pieces}. Take the extra one out.`,
                });

                return;
            }

            // The label itself, scanned again: nothing wrong, nothing to count.
            if (isLabel) {
                setFlash({
                    tone: 'wait',
                    title: 'That is the label',
                    text: stationRef.current
                        ? 'Scan every product first; the label scan at the end seals the parcel.'
                        : 'Now scan the barcode on each product.',
                });

                return;
            }

            // Only a barcode that is on another product is a wrong
            // product; anything else is simply not a product's barcode.
            const other = barcodes[scanned] ?? null;

            if (other === null) {
                setFlash({
                    tone: 'wait',
                    title: 'Not a product barcode',
                    text: 'That barcode is not on any product. Scan the barcode printed on the product itself.',
                });

                return;
            }

            signal(false);
            setFlash({
                tone: 'bad',
                title: 'Wrong product',
                text: `You scanned ${other}. Take it out and scan the product shown.`,
            });
        },
        [prove, barcodes, finish, report],
    );

    const onCode = useCallback(
        async (code: string) => {
            if (live.current) {
                onProduct(live.current, code);

                return;
            }

            const scanned = code.trim().toUpperCase();
            const known = ready.current?.get(scanned);

            // One of the day's parcels: opened at once, from what the page
            // already holds.
            if (known?.check?.length) {
                show({
                    parcel: known,
                    code,
                    rows: known.check,
                    done: {},
                    eye: [],
                });
                begin(known, code);
                setOutcome(null);
                setFlash(null);
                setNote(null);
                setUnsaved((u) => u.filter((x) => x.id !== known.id));
                signal(true);

                return;
            }

            // A product's barcode (the bottle still in front of the camera
            // after its parcel was packed): not a missing parcel.
            if (barcodes[scanned]) {
                setOutcome(null);
                setNote({
                    tone: 'wait',
                    title: 'Scan the label first',
                    text: 'That was a product. Scan the label on the packet, then its products.',
                });

                return;
            }

            setBusy(true);

            try {
                const { ok, data } = await postJson<{
                    ok: boolean;
                    result?: 'open' | 'scanned' | 'already' | 'dispatched';
                    message: string;
                    shipment?: Parcel;
                }>(openRoute().url, { code });

                if (
                    ok &&
                    data.ok &&
                    data.result === 'open' &&
                    data.shipment?.check?.length
                ) {
                    show({
                        parcel: data.shipment,
                        code,
                        rows: data.shipment.check,
                        done: {},
                        eye: [],
                    });
                    begin(data.shipment, code);
                    setOutcome(null);
                    setFlash(null);
                    setNote(null);
                    signal(true);

                    return;
                }

                setNote(null);

                const result: Result =
                    ok && data.ok && data.result !== 'open'
                        ? (data.result ?? 'scanned')
                        : 'stop';
                setOutcome({
                    result,
                    message: data.message,
                    shipment: data.shipment,
                    code,
                });
                signal(result === 'scanned');

                if (result === 'scanned' && data.shipment) {
                    const parcel = data.shipment;
                    setRecent((r) => [parcel, ...r].slice(0, 15));
                    setN((c) => ({
                        ...c,
                        to_scan: Math.max(0, c.to_scan - 1),
                        scanned: c.scanned + 1,
                    }));
                }
            } catch {
                setOutcome({
                    result: 'stop',
                    message: 'No connection. Scan again in a moment.',
                    code,
                });
                signal(false);
            } finally {
                setBusy(false);
            }
        },
        [onProduct, barcodes, begin],
    );

    /** Tell the camera record which products were checked by eye. */
    const passByEye = useCallback(
        (itemIds: number[]) => {
            const link = session.current;
            report(link, async (uuid) => {
                const { ok, data } = await postJson<{
                    ok: boolean;
                    message?: string;
                }>(byEyeRoute(uuid).url, { item_ids: itemIds });

                if (!ok || !data.ok) {
                    signal(false);
                    setFlash({
                        tone: 'bad',
                        title: 'Not passed',
                        text: data.message ?? 'Scan the product instead.',
                    });
                }
            });
        },
        [report],
    );

    /**
     * Enter passes the products that have no barcode on file: the packer
     * has checked them by eye. A product with a barcode must be scanned.
     */
    const onEnter = useCallback(() => {
        const now = live.current;

        if (!now) {
            return;
        }

        const left = now.rows.filter(
            (r) => (now.done[r.item_id] ?? 0) < r.pieces,
        );

        const atTable = stationRef.current !== null && session.current !== null;

        // Every product scanned: Enter is the Packed button. At a camera
        // table the label scan on the sealed packet finishes it instead.
        if (left.length === 0) {
            if (atTable) {
                setFlash({
                    tone: 'wait',
                    title: 'Scan the shipping label',
                    text: 'Seal the packet, then scan its shipping label: that finishes it and takes the sealed photo.',
                });

                return;
            }

            finish(now);

            return;
        }

        if (left.some((r) => r.has_barcode)) {
            signal(false);
            setFlash({
                tone: 'bad',
                title: 'Not finished',
                text: 'Scan the product shown first. Enter marks the parcel packed once everything is in.',
            });

            return;
        }

        const next: Open = {
            ...now,
            done: Object.fromEntries(
                now.rows.map((r) => [r.item_id, r.pieces]),
            ),
            eye: [...new Set([...now.eye, ...left.map((r) => r.item_id)])],
        };
        show(next);

        if (atTable) {
            passByEye(left.map((r) => r.item_id));
            signal(true);
            setFlash({
                tone: 'ok',
                title: 'Everything is in',
                text: 'Close and seal the packet, then scan its shipping label to finish.',
            });

            return;
        }

        finish(next);
    }, [finish, passByEye]);

    const putAside = () => {
        const link = session.current;
        session.current = null;
        report(link, async (uuid) => {
            await postJson(abandonSession(uuid).url, {
                reason: 'Put aside at the table',
            });
        });
        show(null);
        setFlash(null);
    };

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape' && live.current) {
                putAside();
            }
        };

        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, []);

    const cancelIt = async () => {
        const parcel = outcome?.shipment;

        if (!parcel) {
            return;
        }

        setBusy(true);

        try {
            const { ok, data } = await postJson<{
                ok: boolean;
                message: string;
                shipment?: Parcel;
            }>(cancelRoute(parcel.id).url, {});

            if (ok && data.ok) {
                setOutcome((o) =>
                    o
                        ? {
                              ...o,
                              shipment: data.shipment ?? o.shipment,
                              settled: data.message,
                          }
                        : o,
                );
                setN((c) => ({
                    ...c,
                    scanned: Math.max(0, c.scanned - 1),
                    dispatched:
                        outcome?.result === 'dispatched'
                            ? Math.max(0, c.dispatched - 1)
                            : c.dispatched,
                    cancelled: c.cancelled + 1,
                }));
            } else {
                setOutcome((o) =>
                    o ? { ...o, result: 'stop', message: data.message } : o,
                );
            }
        } finally {
            setBusy(false);
        }
    };

    const s = outcome?.shipment;
    const dayLabel = new Date(`${date}T00:00:00`).toLocaleDateString('en-IN', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });

    return (
        <>
            <Head title="Scan parcels" />
            {/* On a wide screen the scanner stays on the left and the parcel
                being packed fills the right; on a phone they stack. */}
            <div className="space-y-4 lg:grid lg:grid-cols-[23rem_minmax(0,1fr)] lg:items-start lg:gap-5 lg:space-y-0">
                <div className="space-y-4 lg:col-start-1 lg:row-start-1">
                    <div>
                        <h1 className="text-lg font-semibold">Scan parcels</h1>
                        <p className="text-muted-foreground text-sm">
                            {station
                                ? 'Scan the label: the camera starts recording this order. Scan each product as it goes in. When all are in, seal the packet and scan its shipping label: that packs it.'
                                : 'Scan the label: the screen shows what goes in. Scan each product as it goes in. When all are in, press Enter: the parcel is packed and the screen waits for the next label.'}
                        </p>
                    </div>

                    <div className="bg-card flex items-center gap-2 rounded-2xl border p-2">
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label="Day before"
                            onClick={() => shift(-1)}
                        >
                            <ChevronLeft className="size-5" />
                        </Button>
                        <div className="min-w-0 flex-1 text-center">
                            <p className="text-sm font-semibold">
                                {is_today ? 'Today · ' : ''}
                                {dayLabel}
                            </p>
                            <Input
                                type="date"
                                value={date}
                                onChange={(e) =>
                                    e.target.value && goTo(e.target.value)
                                }
                                className="mx-auto mt-1 h-8 w-40 text-center text-xs"
                                aria-label="Choose the day"
                            />
                        </div>
                        <Button
                            variant="ghost"
                            size="icon"
                            aria-label="Day after"
                            onClick={() => shift(1)}
                        >
                            <ChevronRight className="size-5" />
                        </Button>
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="bg-card rounded-2xl border p-3">
                            <p className="text-muted-foreground text-xs uppercase">
                                To scan
                            </p>
                            <p className="text-3xl font-semibold tabular-nums">
                                {n.to_scan}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                by {cutoff}
                            </p>
                        </div>
                        <div className="bg-card rounded-2xl border p-3">
                            <p className="text-muted-foreground text-xs uppercase">
                                Scanned
                            </p>
                            <p className="text-3xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                                {n.scanned}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {n.dispatched} dispatched · {n.cancelled}{' '}
                                cancelled
                            </p>
                        </div>
                    </div>

                    {no_barcode.length > 0 && !open && (
                        <div className="rounded-2xl border border-red-500/40 bg-red-500/10 p-3 text-sm">
                            <p className="font-semibold text-red-700 dark:text-red-300">
                                {no_barcode.length}{' '}
                                {no_barcode.length === 1
                                    ? 'product to pack has'
                                    : 'products to pack have'}{' '}
                                no barcode on file
                            </p>
                            <p className="mt-0.5">
                                {no_barcode.map((p) => p.name).join(' · ')}
                            </p>
                            <p className="text-muted-foreground mt-1 text-xs">
                                These are checked by eye, not by scan. Ask the
                                office to add the barcode on the product&rsquo;s
                                page.
                            </p>
                        </div>
                    )}

                    {stations.length > 0 && (
                        <div
                            className={cn(
                                'bg-card space-y-2 rounded-2xl border p-3',
                                station &&
                                    light &&
                                    (light.blocks || !light.agent_online) &&
                                    'border-2 border-red-600',
                            )}
                        >
                            <label className="flex items-center gap-2 text-sm font-semibold">
                                <Video className="size-4" />
                                Packing table
                                <select
                                    className="border-input bg-background ml-auto h-9 rounded-md border px-2 text-sm font-normal"
                                    value={stationId ?? ''}
                                    disabled={open !== null}
                                    onChange={(e) =>
                                        chooseStation(
                                            e.target.value
                                                ? Number(e.target.value)
                                                : null,
                                        )
                                    }
                                >
                                    <option value="">No camera table</option>
                                    {stations.map((st) => (
                                        <option key={st.id} value={st.id}>
                                            {st.name} ({st.code})
                                        </option>
                                    ))}
                                </select>
                            </label>
                            {station && (
                                <p
                                    className={cn(
                                        'text-xs font-semibold',
                                        !light
                                            ? 'text-muted-foreground'
                                            : light.blocks ||
                                                !light.agent_online
                                              ? 'text-red-700 dark:text-red-300'
                                              : light.down.length > 0
                                                ? 'text-amber-700 dark:text-amber-300'
                                                : 'text-emerald-700 dark:text-emerald-300',
                                    )}
                                >
                                    {!light
                                        ? 'Checking the camera…'
                                        : !light.agent_online
                                          ? 'Recorder not connected: packing here is not recorded. Tell the supervisor.'
                                          : light.down.length > 0
                                            ? `Camera down: ${light.down.join(', ')}.${light.blocks ? ' Packing is stopped until it is back.' : ''}`
                                            : `Camera recording (${light.cameras.map((c) => c.name).join(', ')}). Scan the label to start.`}
                                </p>
                            )}
                            {!station && guarded_stores.length > 0 && (
                                <p className="text-xs font-semibold text-amber-700 dark:text-amber-300">
                                    Choose your table: parcels packed without
                                    the camera cannot be handed to the courier.
                                </p>
                            )}
                        </div>
                    )}

                    <Scanner
                        onCode={onCode}
                        busy={busy}
                        placeholder={
                            open
                                ? 'Scan the barcode on each product…'
                                : "Start scanning: scan the label's barcode…"
                        }
                        repeatMs={1200}
                        formats={LINE_FORMATS}
                        captureKeys
                        onEnter={onEnter}
                    />
                    {!open && (
                        <div className="bg-card rounded-2xl border p-3 text-sm">
                            <p className="font-semibold">
                                Which barcode to scan on the label
                            </p>
                            <ul className="text-muted-foreground mt-1 space-y-0.5 text-xs">
                                <li>
                                    <span className="text-foreground font-semibold">
                                        Flipkart:
                                    </span>{' '}
                                    the long barcode at the bottom, with the
                                    FMPC number above it
                                </li>
                                <li>
                                    <span className="text-foreground font-semibold">
                                        Website (SF360), Meesho, Amazon:
                                    </span>{' '}
                                    the long barcode at the top, with the AWB
                                    under it
                                </li>
                                <li>
                                    The square codes are ignored. You can also
                                    type the AWB or order number.
                                </li>
                            </ul>
                        </div>
                    )}
                </div>

                <div className="space-y-4 lg:sticky lg:top-18 lg:col-start-2 lg:row-span-2 lg:row-start-1">
                    {unsaved.length > 0 && (
                        <div
                            role="alert"
                            className="rounded-2xl border-2 border-red-600 bg-red-500/15 p-4"
                        >
                            <p className="text-lg font-bold text-red-700 dark:text-red-300">
                                {unsaved.length === 1
                                    ? '1 parcel was not saved as packed'
                                    : `${unsaved.length} parcels were not saved as packed`}
                            </p>
                            <ul className="mt-1 space-y-1 text-sm">
                                {unsaved.map((u) => (
                                    <li key={u.id}>
                                        <span className="font-semibold">
                                            {u.ref}
                                        </span>
                                        : {u.message}
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 text-sm">
                                Keep these packets aside and scan their labels
                                again.
                            </p>
                        </div>
                    )}

                    {!open && !outcome && (
                        <div
                            role="status"
                            aria-live="polite"
                            className={cn(
                                'bg-card text-muted-foreground min-h-96 flex-col items-center justify-center gap-3 rounded-2xl border-2 border-dashed p-8 text-center',
                                note ? 'flex' : 'hidden lg:flex',
                                note?.tone === 'ok' &&
                                    'border-solid border-emerald-600 bg-emerald-500/10',
                                note?.tone === 'wait' &&
                                    'border-solid border-amber-500 bg-amber-400/15',
                                note?.tone === 'bad' &&
                                    'border-solid border-red-600 bg-red-500/15',
                            )}
                        >
                            {note?.tone === 'ok' ? (
                                <CheckCircle2 className="size-14 text-emerald-600" />
                            ) : note?.tone === 'bad' ? (
                                <OctagonX className="size-14 text-red-600" />
                            ) : (
                                <PackageCheck className="size-14" />
                            )}
                            <p
                                className={cn(
                                    'text-foreground text-3xl font-bold',
                                    note?.tone === 'ok' &&
                                        'text-emerald-700 dark:text-emerald-300',
                                    note?.tone === 'bad' &&
                                        'text-red-700 dark:text-red-300',
                                )}
                            >
                                {note?.title ??
                                    'Scan the sticker on the packet'}
                            </p>
                            <p className="text-base">
                                {note?.text ??
                                    'The product to pack will show here.'}
                            </p>
                            {note?.tone === 'ok' && (
                                <p className="text-foreground text-xl font-semibold">
                                    Scan the sticker on the next packet
                                </p>
                            )}
                        </div>
                    )}

                    {open && (
                        <PackStage
                            open={open}
                            flash={flash}
                            busy={busy}
                            canPassByEye={can_pass_by_eye}
                            onPassByEye={(row) => {
                                if (live.current) {
                                    prove(live.current, row, row.pieces, true);
                                    passByEye([row.item_id]);
                                }
                            }}
                            atTable={station !== null}
                            weighs={station?.weight_check ?? false}
                            grams={grams}
                            onGrams={setGrams}
                            onEnter={onEnter}
                            onPutAside={putAside}
                        />
                    )}

                    {outcome && !open && (
                        <section
                            role="status"
                            aria-live="assertive"
                            className={cn(
                                'rounded-2xl border-2 p-4',
                                outcome.result === 'scanned' &&
                                    'border-emerald-600 bg-emerald-500/15',
                                (outcome.result === 'already' ||
                                    outcome.result === 'dispatched') &&
                                    'border-amber-500 bg-amber-400/20',
                                outcome.result === 'stop' &&
                                    'border-red-600 bg-red-500/15',
                            )}
                        >
                            <div className="flex items-center gap-3">
                                {outcome.result === 'stop' ? (
                                    <OctagonX className="size-12 shrink-0 text-red-600" />
                                ) : outcome.result === 'already' ||
                                  outcome.result === 'dispatched' ? (
                                    <AlertTriangle className="size-12 shrink-0 text-amber-600" />
                                ) : (
                                    <CheckCircle2 className="size-12 shrink-0 text-emerald-600" />
                                )}
                                <div>
                                    <p
                                        className={cn(
                                            'text-3xl font-bold tracking-wide',
                                            outcome.result === 'stop' &&
                                                'text-red-700 dark:text-red-300',
                                            (outcome.result === 'already' ||
                                                outcome.result ===
                                                    'dispatched') &&
                                                'text-amber-800 dark:text-amber-200',
                                            outcome.result === 'scanned' &&
                                                'text-emerald-700 dark:text-emerald-300',
                                        )}
                                    >
                                        {outcome.result === 'stop'
                                            ? 'STOP'
                                            : outcome.result === 'already'
                                              ? 'ALREADY SCANNED'
                                              : outcome.result === 'dispatched'
                                                ? 'ALREADY DISPATCHED'
                                                : 'SCANNED'}
                                    </p>
                                    <p className="text-sm">{outcome.message}</p>
                                </div>
                            </div>

                            {(outcome.result === 'already' ||
                                outcome.result === 'dispatched') &&
                                s && (
                                    <div className="mt-4">
                                        {outcome.settled ? (
                                            <p className="rounded-xl bg-white/60 px-3 py-2 text-sm font-semibold dark:bg-black/20">
                                                {outcome.settled}
                                            </p>
                                        ) : (
                                            can_cancel && (
                                                <Button
                                                    size="lg"
                                                    variant="destructive"
                                                    className="h-14 w-full text-base"
                                                    disabled={busy}
                                                    onClick={cancelIt}
                                                >
                                                    Order cancelled
                                                </Button>
                                            )
                                        )}
                                    </div>
                                )}

                            {s && (
                                <div className="mt-4 space-y-3">
                                    {s.picks.length > 1 && (
                                        <p className="rounded-xl bg-amber-500/20 px-3 py-2 text-base font-semibold text-amber-900 dark:text-amber-100">
                                            {s.picks.length} different products,{' '}
                                            {pieceCount(s)} pieces in this
                                            parcel. Put every one in.
                                        </p>
                                    )}
                                    <div className="space-y-2">
                                        {s.picks.length === 0
                                            ? s.lines.map((l) => (
                                                  <div
                                                      key={l.id}
                                                      className="bg-background rounded-xl border p-3"
                                                  >
                                                      <p className="text-lg font-semibold">
                                                          {l.seller_sku} ×{' '}
                                                          {l.quantity}
                                                      </p>
                                                  </div>
                                              ))
                                            : s.picks.map((pick) => {
                                                  const picture =
                                                      s.pictures?.find(
                                                          (p) =>
                                                              p.item_id ===
                                                              pick.item_id,
                                                      );
                                                  const pieces = Number(
                                                      pick.units,
                                                  );

                                                  return (
                                                      <div
                                                          key={pick.item_id}
                                                          className="bg-background flex items-center gap-3 rounded-xl border p-3"
                                                      >
                                                          {picture && (
                                                              <img
                                                                  src={
                                                                      picture.url
                                                                  }
                                                                  alt=""
                                                                  className="size-16 shrink-0 rounded-lg border object-contain"
                                                              />
                                                          )}
                                                          <div className="min-w-0 flex-1">
                                                              <p className="text-lg leading-tight font-semibold">
                                                                  {pick.item}
                                                              </p>
                                                              <p className="text-muted-foreground truncate text-xs">
                                                                  {pick.skus.join(
                                                                      ', ',
                                                                  )}
                                                              </p>
                                                          </div>
                                                          <div className="text-right">
                                                              <p className="text-muted-foreground text-xs font-semibold uppercase">
                                                                  Pick
                                                              </p>
                                                              <p className="text-4xl leading-none font-bold tabular-nums">
                                                                  {pieces}
                                                              </p>
                                                              <p className="text-muted-foreground text-xs">
                                                                  {pieces === 1
                                                                      ? 'piece'
                                                                      : 'pieces'}
                                                              </p>
                                                          </div>
                                                      </div>
                                                  );
                                              })}
                                    </div>
                                    <p className="text-muted-foreground text-sm">
                                        <span className="font-mono">
                                            {s.awb ?? outcome.code}
                                        </span>{' '}
                                        · {s.marketplace} ·{' '}
                                        {courierName(s.courier)} ·{' '}
                                        {s.payment_label}
                                    </p>
                                </div>
                            )}
                        </section>
                    )}
                </div>

                {recent.length > 0 && (
                    <section className="bg-card rounded-2xl border lg:col-start-1 lg:row-start-2">
                        <h2 className="flex items-center gap-2 border-b px-4 py-3 text-sm font-semibold">
                            <PackageCheck className="size-4" />
                            Scanned by you today
                        </h2>
                        <ul className="divide-y text-sm">
                            {recent.map((p) => (
                                <li
                                    key={p.id}
                                    className="flex items-center gap-3 px-4 py-2"
                                >
                                    <span className="font-mono text-xs">
                                        {p.awb}
                                    </span>
                                    <span className="flex-1 truncate">
                                        {describeParcel(p)}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {courierName(p.courier)} ·{' '}
                                        {when(p.packed_at)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}

/**
 * The open parcel, large enough to read from across the packing table:
 * where the order came from, what goes in, and how much of it is in.
 */
function PackStage({
    open,
    flash,
    busy,
    canPassByEye,
    onPassByEye,
    onEnter,
    onPutAside,
    atTable,
    weighs,
    grams,
    onGrams,
}: {
    open: Open;
    flash: Flash | null;
    busy: boolean;
    canPassByEye: boolean;
    onPassByEye: (row: PackCheckRow) => void;
    onEnter: () => void;
    onPutAside: () => void;
    atTable: boolean;
    weighs: boolean;
    grams: string;
    onGrams: (grams: string) => void;
}) {
    const { parcel, rows, done } = open;
    const left = rows.filter((r) => (done[r.item_id] ?? 0) < r.pieces);
    const next = left[0]?.item_id;
    const onlyByEye = left.length > 0 && left.every((r) => !r.has_barcode);
    const tone = flash?.tone ?? 'wait';
    const circle = 2 * Math.PI * 40;

    return (
        <section
            role="status"
            aria-live="assertive"
            className={cn(
                'bg-card @container overflow-hidden rounded-2xl border-2 shadow-lg',
                tone === 'ok' &&
                    'border-emerald-600 ring-4 ring-emerald-500/20',
                tone === 'bad' && 'border-red-600 ring-4 ring-red-500/25',
                tone === 'wait' && 'border-amber-500',
            )}
        >
            <style>{`@keyframes pack-shake{20%{transform:translateX(-8px)}40%{transform:translateX(8px)}60%{transform:translateX(-5px)}80%{transform:translateX(5px)}}@keyframes pack-rise{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}@media (prefers-reduced-motion:reduce){[data-pack-anim]{animation:none!important}}`}</style>

            <div className="flex flex-wrap items-center gap-x-5 gap-y-2 border-b px-4 py-3">
                <span className="bg-foreground text-background rounded-xl px-4 py-1.5 text-2xl font-bold @3xl:text-3xl">
                    {parcel.marketplace ?? 'Order'}
                </span>
                <div className="min-w-0">
                    <p className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                        Order no.
                    </p>
                    <p className="text-2xl leading-tight font-bold break-all tabular-nums @3xl:text-4xl">
                        {parcel.order_number ?? parcel.awb ?? open.code}
                    </p>
                </div>
                <p className="text-muted-foreground ml-auto text-right text-sm">
                    {courierName(parcel.courier)} · {parcel.payment_label}
                    <br />
                    <span className="font-mono">{parcel.awb}</span>
                </p>
            </div>

            <div
                // A new message replays the shake.
                key={`${flash?.title}${flash?.text}`}
                data-pack-anim
                className={cn(
                    'flex items-center gap-3 px-4 py-3',
                    tone === 'bad' && 'animate-[pack-shake_0.4s]',
                    tone === 'ok' &&
                        'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
                    tone === 'bad' &&
                        'bg-red-500/15 text-red-700 dark:text-red-300',
                    tone === 'wait' &&
                        'bg-amber-400/20 text-amber-800 dark:text-amber-200',
                )}
            >
                {tone === 'bad' ? (
                    <OctagonX className="size-11 shrink-0" />
                ) : tone === 'ok' ? (
                    <CheckCircle2 className="size-11 shrink-0" />
                ) : (
                    <PackageCheck className="size-11 shrink-0" />
                )}
                <div>
                    <p className="text-2xl font-bold tracking-wide uppercase @3xl:text-3xl">
                        {flash?.title ??
                            (rows.length > 1
                                ? `Put these ${rows.length} products in the packet`
                                : 'Put this in the packet')}
                    </p>
                    <p className="text-sm font-medium">
                        {flash?.text ??
                            (onlyByEye
                                ? 'No barcode on file. Check by eye, then press Enter.'
                                : 'Scan each product as it goes in.')}
                    </p>
                </div>
            </div>

            <div className="space-y-3 p-4">
                {rows.map((row, i) => {
                    const got = done[row.item_id] ?? 0;
                    const complete = got >= row.pieces;

                    return (
                        <div
                            key={row.item_id}
                            data-pack-anim
                            style={{ animationDelay: `${i * 70}ms` }}
                            className={cn(
                                'bg-background grid animate-[pack-rise_0.35s_both] grid-cols-[5.5rem_minmax(0,1fr)] items-center gap-4 rounded-2xl border p-3 transition-colors @3xl:grid-cols-[minmax(9rem,16rem)_minmax(0,1fr)_auto] @3xl:gap-6 @3xl:p-4',
                                complete &&
                                    'border-emerald-600 bg-emerald-500/10',
                                !complete &&
                                    row.item_id === next &&
                                    rows.length > 1 &&
                                    'border-primary ring-primary/20 ring-4',
                            )}
                        >
                            <div className="relative">
                                {row.photo ? (
                                    <img
                                        src={row.photo}
                                        alt=""
                                        className="aspect-square w-full rounded-xl bg-white object-contain"
                                    />
                                ) : (
                                    <div className="text-muted-foreground bg-muted flex aspect-square w-full items-center justify-center rounded-xl text-center text-xs">
                                        No photo
                                    </div>
                                )}
                                {row.pieces > 1 && (
                                    <span className="bg-primary text-primary-foreground absolute -top-2 -right-2 rounded-full px-3 py-1 text-xl font-bold shadow">
                                        × {row.pieces}
                                    </span>
                                )}
                            </div>
                            <div className="min-w-0">
                                <p className="text-3xl leading-[1.05] font-bold text-balance break-words @3xl:text-5xl @5xl:text-6xl">
                                    {row.name}
                                </p>
                                {row.size && (
                                    <p className="bg-primary text-primary-foreground mt-2 inline-block rounded-xl px-4 py-1 text-2xl font-bold @3xl:text-4xl">
                                        {row.size}
                                    </p>
                                )}
                            </div>
                            <div className="col-span-2 flex items-center gap-3 @3xl:col-span-1 @3xl:flex-col @3xl:gap-2">
                                <div className="relative size-24 shrink-0">
                                    <svg
                                        viewBox="0 0 96 96"
                                        className="size-24 -rotate-90"
                                    >
                                        <circle
                                            cx="48"
                                            cy="48"
                                            r="40"
                                            fill="none"
                                            strokeWidth="9"
                                            className="stroke-muted"
                                        />
                                        <circle
                                            cx="48"
                                            cy="48"
                                            r="40"
                                            fill="none"
                                            strokeWidth="9"
                                            strokeLinecap="round"
                                            strokeDasharray={circle}
                                            strokeDashoffset={
                                                circle * (1 - got / row.pieces)
                                            }
                                            className={cn(
                                                'transition-[stroke-dashoffset] duration-500',
                                                complete
                                                    ? 'stroke-emerald-600'
                                                    : 'stroke-primary',
                                            )}
                                        />
                                    </svg>
                                    <span
                                        className={cn(
                                            'absolute inset-0 flex items-center justify-center text-2xl font-bold tabular-nums',
                                            complete && 'text-emerald-600',
                                        )}
                                    >
                                        {complete
                                            ? '✓'
                                            : `${got}/${row.pieces}`}
                                    </span>
                                </div>
                                <div className="text-center text-xs font-semibold">
                                    {complete ? (
                                        <span className="text-emerald-700 dark:text-emerald-300">
                                            {open.eye.includes(row.item_id)
                                                ? 'Checked by eye'
                                                : 'Scanned'}
                                        </span>
                                    ) : !row.has_barcode ? (
                                        <span className="text-amber-700 dark:text-amber-300">
                                            No barcode: check by eye, press
                                            Enter
                                        </span>
                                    ) : (
                                        <>
                                            <span className="text-muted-foreground">
                                                Scan this product
                                            </span>
                                            {canPassByEye && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="mt-1 block"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        onPassByEye(row)
                                                    }
                                                >
                                                    Barcode won&rsquo;t scan
                                                </Button>
                                            )}
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="flex flex-wrap items-center gap-2 border-t px-4 py-3">
                {atTable && (
                    <span className="flex items-center gap-1.5 rounded-full bg-red-600 px-3 py-1 text-xs font-bold text-white">
                        <Video className="size-3.5" /> REC
                    </span>
                )}
                {atTable && weighs && (
                    <label className="flex items-center gap-2 text-sm font-semibold">
                        Weight
                        <Input
                            type="number"
                            inputMode="numeric"
                            min={1}
                            className="h-12 w-28 text-lg"
                            value={grams}
                            onChange={(e) => onGrams(e.target.value)}
                            onKeyDown={(e) => {
                                // Enter leaves the box so the scanner gets
                                // the label scan, not this field.
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    e.currentTarget.blur();
                                }
                            }}
                            placeholder="grams"
                        />
                    </label>
                )}
                {left.length === 0 && atTable && (
                    <p className="rounded-xl bg-emerald-600 px-4 py-3 text-lg font-bold text-white">
                        Seal it, then scan the shipping label
                    </p>
                )}
                {left.length === 0 && !atTable && (
                    <Button
                        type="button"
                        size="lg"
                        className="h-14 bg-emerald-600 px-8 text-lg text-white hover:bg-emerald-700"
                        disabled={busy}
                        onClick={onEnter}
                    >
                        Packed (Enter)
                    </Button>
                )}
                {onlyByEye && (
                    <Button
                        type="button"
                        size="lg"
                        className="h-12 text-base"
                        disabled={busy}
                        onClick={onEnter}
                    >
                        Checked by eye: packed (Enter)
                    </Button>
                )}
                <Button
                    type="button"
                    variant="ghost"
                    disabled={busy}
                    onClick={onPutAside}
                >
                    Put this parcel aside (Esc)
                </Button>
                <p className="text-muted-foreground ml-auto text-xs">
                    {atTable
                        ? 'The camera is recording this parcel. It is packed when every product is in and its label is scanned on the sealed packet.'
                        : 'Nothing is packed until every product is in and you press Enter.'}
                </p>
            </div>
        </section>
    );
}
