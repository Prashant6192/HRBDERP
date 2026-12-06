import { Head, useForm } from '@inertiajs/react';
import { FileUp, Keyboard, Plus, Printer, Trash2 } from 'lucide-react';
import {
    useEffect,
    useMemo,
    useRef,
    useState,
    type ChangeEvent,
    type FormEvent,
} from 'react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import {
    bars as barsRoute,
    index as labelsIndex,
    print as printRoute,
    read as readRoute,
    store,
    update,
} from '@/routes/amazon-labels';

type Product = {
    id: number;
    product_name: string;
    fnsku: string;
    seller_sku: string | null;
    mrp: string;
    is_active: boolean;
};

/** One product on the print list. Every field can be typed by hand. */
type Row = {
    key: number;
    code: string;
    name: string;
    mrp: string;
    mfg: string;
    exp: string;
    copies: string;
};

type BarList = [number, number][] | null;

const blank = {
    product_name: '',
    fnsku: '',
    seller_sku: '',
    mrp: '',
    is_active: true,
};

/** What a Code 128 barcode can carry. */
const PRINTABLE = /^[\x20-\x7E]+$/;

function monthLabel(v: string): string {
    if (!v) {
        return '—';
    }

    const [y, m] = v.split('-').map(Number);

    return new Date(y, m - 1, 1)
        .toLocaleString('en-IN', { month: 'short', year: 'numeric' })
        .toUpperCase();
}

/** What stops a row from printing, in words, or null when it can print. */
function problem(row: Row, most: number): string | null {
    const code = row.code.trim();

    if (code === '') {
        return 'Type the Amazon code.';
    }

    if (!PRINTABLE.test(code) || code.length > 32) {
        return 'The Amazon code can hold only plain letters, digits and signs.';
    }

    if (row.name.trim() === '') {
        return 'Type the product name.';
    }

    if (!(Number(row.mrp) > 0)) {
        return 'Type the MRP.';
    }

    const copies = Number(row.copies);

    if (!Number.isInteger(copies) || copies < 1 || copies > most) {
        return `Labels must be between 1 and ${most}.`;
    }

    if (row.mfg !== '' && row.exp !== '' && row.exp <= row.mfg) {
        return 'The expiry date must be after the manufacturing date.';
    }

    return null;
}

/** The sticker at its real size, as the PDF prints it. */
function AmazonLabel({ row, bars }: { row: Row; bars: BarList }) {
    return (
        <div
            className="relative shrink-0 overflow-hidden bg-white text-black"
            style={{
                width: '50mm',
                height: '25mm',
                fontFamily: 'Arial, Helvetica, sans-serif',
            }}
        >
            <div
                className="absolute"
                style={{
                    left: '2.5mm',
                    right: '2.5mm',
                    top: '1.4mm',
                    height: '6.6mm',
                }}
            >
                {bars ? (
                    <svg
                        viewBox="0 0 100 10"
                        preserveAspectRatio="none"
                        className="block h-full w-full"
                        aria-hidden="true"
                    >
                        {bars.map(([x, w], i) => (
                            <rect
                                key={i}
                                x={x}
                                y={0}
                                width={w}
                                height={10}
                                fill="#000"
                            />
                        ))}
                    </svg>
                ) : (
                    <div className="flex h-full items-center justify-center text-[2mm] text-neutral-500">
                        {row.code.trim() === ''
                            ? 'The barcode appears once the code is typed'
                            : 'Drawing the barcode…'}
                    </div>
                )}
            </div>
            <div
                className="absolute text-center whitespace-nowrap"
                style={{
                    left: '2.5mm',
                    right: '2.5mm',
                    top: '8.2mm',
                    fontSize: '1.9mm',
                    letterSpacing: '0.15mm',
                }}
            >
                {row.code.trim()}
            </div>
            <div
                className="absolute text-right"
                style={{ right: '2.5mm', top: '8.4mm', fontSize: '1.62mm' }}
            >
                New
            </div>
            <div
                className="absolute overflow-hidden font-bold"
                style={{
                    left: '2.5mm',
                    right: '2.5mm',
                    top: '11.1mm',
                    height: '5.6mm',
                    fontSize: '1.76mm',
                    lineHeight: '2.7mm',
                }}
            >
                {row.name}
            </div>
            <div
                className="absolute font-bold whitespace-nowrap"
                style={{ left: '2.5mm', top: '17mm', fontSize: '2.25mm' }}
            >
                MRP ₹{row.mrp || '—'}{' '}
                <span className="font-normal" style={{ fontSize: '1.48mm' }}>
                    (incl. of all taxes)
                </span>
            </div>
            <div
                className="absolute whitespace-nowrap"
                style={{ left: '2.5mm', top: '21.3mm', fontSize: '1.76mm' }}
            >
                <b>MFG</b> {monthLabel(row.mfg)} &nbsp; <b>EXP</b>{' '}
                {monthLabel(row.exp)}
            </div>
        </div>
    );
}

export default function AmazonLabels({
    products,
    most,
    lines,
    can,
}: {
    products: Product[];
    most: number;
    lines: number;
    can: { manage: boolean; print: boolean };
}) {
    const nextKey = useRef(1);
    const fileInput = useRef<HTMLInputElement>(null);
    const [rows, setRows] = useState<Row[]>([]);
    const [focused, setFocused] = useState<number | null>(null);
    const [mfg, setMfg] = useState('');
    const [exp, setExp] = useState('');
    const [pick, setPick] = useState('');
    const [reading, setReading] = useState(false);
    const [fileNote, setFileNote] = useState<{
        ok: boolean;
        text: string;
    } | null>(null);
    const [barCache, setBarCache] = useState<Record<string, BarList>>({});

    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const form = useForm({ ...blank });

    const active = products.filter((p) => p.is_active);
    const byCode = useMemo(
        () => new Map(products.map((p) => [p.fnsku.toUpperCase(), p])),
        [products],
    );

    const add = (partial: Partial<Row>) => {
        const key = nextKey.current++;
        setRows((all) => [
            ...all,
            {
                key,
                code: '',
                name: '',
                mrp: '',
                mfg,
                exp,
                copies: '',
                ...partial,
            },
        ]);
        setFocused(key);
    };

    const change = (key: number, field: keyof Row, value: string) =>
        setRows((all) =>
            all.map((r) => (r.key === key ? { ...r, [field]: value } : r)),
        );

    const addProduct = (p: Product) =>
        add({ code: p.fnsku, name: p.product_name, mrp: p.mrp });

    const shown = rows.find((r) => r.key === focused) ?? rows[0] ?? null;
    const shownCode = shown?.code.trim().toUpperCase() ?? '';

    // The bars of whatever code is on show, asked for once and kept.
    useEffect(() => {
        if (
            shownCode === '' ||
            !PRINTABLE.test(shownCode) ||
            shownCode in barCache
        ) {
            return;
        }

        let stale = false;
        const timer = window.setTimeout(() => {
            fetch(barsRoute({ query: { code: shownCode } }).url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then((r) => (r.ok ? r.json() : { bars: null }))
                .then((d: { bars: BarList }) => {
                    if (!stale) {
                        setBarCache((c) => ({ ...c, [shownCode]: d.bars }));
                    }
                })
                .catch(() => undefined);
        }, 250);

        return () => {
            stale = true;
            window.clearTimeout(timer);
        };
    }, [shownCode, barCache]);

    const readFile = async (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';

        if (!file) {
            return;
        }

        setReading(true);
        setFileNote(null);

        try {
            const body = new FormData();
            body.append('file', file);
            const response = await fetch(readRoute().url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': decodeURIComponent(
                        document.cookie.match(
                            /(?:^|; )XSRF-TOKEN=([^;]+)/,
                        )?.[1] ?? '',
                    ),
                },
                body,
            });
            const data = (await response.json()) as {
                codes?: { code: string; count: number }[];
                total?: number;
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!response.ok || !data.codes) {
                setFileNote({
                    ok: false,
                    text:
                        data.errors?.file?.[0] ??
                        data.message ??
                        'The file could not be read. Try again.',
                });

                return;
            }

            const fresh = data.codes.map(({ code, count }) => {
                const p = byCode.get(code.toUpperCase());

                return {
                    key: nextKey.current++,
                    code,
                    name: p?.product_name ?? '',
                    mrp: p?.mrp ?? '',
                    mfg,
                    exp,
                    copies: String(count),
                };
            });
            const unknown = fresh.filter((r) => r.name === '').length;

            setRows(fresh);
            setFocused(fresh[0]?.key ?? null);
            setFileNote({
                ok: true,
                text:
                    `${file.name}: ${data.total} labels of ${fresh.length} product(s).` +
                    (unknown > 0
                        ? ` ${unknown} code(s) are not on file: type their name and MRP below.`
                        : ''),
            });
        } catch {
            setFileNote({
                ok: false,
                text: 'The file could not be sent. Check the connection and try again.',
            });
        } finally {
            setReading(false);
        }
    };

    const problems = rows.map((r) => problem(r, most));
    const total = rows.reduce((sum, r) => sum + (Number(r.copies) || 0), 0);
    const firstProblem =
        rows.length === 0
            ? null
            : (problems.find((p) => p !== null) ??
              (total > most
                  ? `Print at most ${most} labels in one file.`
                  : null));
    const canPrint = can.print && rows.length > 0 && firstProblem === null;

    const printUrl = useMemo(() => {
        const query = new URLSearchParams();

        rows.forEach((r, i) => {
            query.set(`lines[${i}][code]`, r.code.trim());
            query.set(`lines[${i}][name]`, r.name.trim());
            query.set(`lines[${i}][mrp]`, r.mrp.trim());
            query.set(`lines[${i}][mfg]`, r.mfg);
            query.set(`lines[${i}][exp]`, r.exp);
            query.set(`lines[${i}][copies]`, r.copies.trim());
        });

        return `${printRoute().url}?${query.toString()}`;
    }, [rows]);

    const edit = (p: Product) => {
        setEditing(p.id);
        form.clearErrors();
        form.setData({
            product_name: p.product_name,
            fnsku: p.fnsku,
            seller_sku: p.seller_sku ?? '',
            mrp: p.mrp,
            is_active: p.is_active,
        });
    };

    const save = (e: FormEvent) => {
        e.preventDefault();

        if (editing === 'new') {
            form.post(store().url, {
                preserveScroll: true,
                onSuccess: () => setEditing(null),
            });
        } else if (editing !== null) {
            form.patch(update(editing).url, {
                preserveScroll: true,
                onSuccess: () => setEditing(null),
            });
        }
    };

    return (
        <>
            <Head title="Amazon Labels" />
            <div className="flex flex-1 flex-col gap-6 p-4 sm:p-6">
                <PageHeader
                    title="Amazon Labels"
                    description="One sticker for each bottle sent to Amazon (50 × 25 mm, two side by side on the 100 mm roll): Amazon's barcode with the product name, MRP and dates. Add products from the list, type one in by hand, or upload the label file Amazon gives for a shipment."
                />

                <section className="bg-card overflow-hidden rounded-2xl border">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                        <h2 className="text-sm font-semibold">Print list</h2>
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                id="az-pick"
                                aria-label="Add a product from the list"
                                className="border-input bg-background h-9 max-w-64 rounded-md border px-2 text-sm"
                                value={pick}
                                onChange={(e) => {
                                    const p = products.find(
                                        (x) => String(x.id) === e.target.value,
                                    );

                                    if (p) {
                                        addProduct(p);
                                    }

                                    setPick('');
                                }}
                            >
                                <option value="">Add a product…</option>
                                {active.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.product_name} · ₹{p.mrp}
                                    </option>
                                ))}
                            </select>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => add({})}
                            >
                                <Keyboard className="size-4" />
                                Type one in
                            </Button>
                            {can.print && (
                                <>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={reading}
                                        onClick={() =>
                                            fileInput.current?.click()
                                        }
                                    >
                                        <FileUp className="size-4" />
                                        {reading
                                            ? 'Reading…'
                                            : "Upload Amazon's label file"}
                                    </Button>
                                    <input
                                        ref={fileInput}
                                        id="az-file"
                                        type="file"
                                        accept="application/pdf"
                                        className="hidden"
                                        onChange={readFile}
                                    />
                                </>
                            )}
                        </div>
                    </div>

                    <div className="grid gap-4 p-4">
                        <div className="flex flex-wrap items-end gap-3">
                            <div className="grid gap-1">
                                <Label htmlFor="az-mfg">
                                    Manufacturing date
                                </Label>
                                <Input
                                    id="az-mfg"
                                    type="month"
                                    value={mfg}
                                    onChange={(e) => setMfg(e.target.value)}
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="az-exp">Expiry date</Label>
                                <Input
                                    id="az-exp"
                                    type="month"
                                    value={exp}
                                    onChange={(e) => setExp(e.target.value)}
                                />
                            </div>
                            <Button
                                variant="outline"
                                disabled={rows.length === 0}
                                onClick={() =>
                                    setRows((all) =>
                                        all.map((r) => ({ ...r, mfg, exp })),
                                    )
                                }
                            >
                                Put these dates on every row
                            </Button>
                            <p className="text-muted-foreground max-w-md text-xs">
                                New rows start with these dates. Each row's
                                dates can still be typed on the row itself.
                            </p>
                        </div>

                        {fileNote && (
                            <p
                                role="status"
                                className={cn(
                                    'text-sm',
                                    fileNote.ok
                                        ? 'text-emerald-700 dark:text-emerald-300'
                                        : 'text-red-700 dark:text-red-300',
                                )}
                            >
                                {fileNote.text}
                            </p>
                        )}

                        {rows.length === 0 ? (
                            <p className="text-muted-foreground bg-muted/40 rounded-xl px-4 py-8 text-center text-sm">
                                Nothing to print yet. Add a product from the
                                list, type one in by hand, or upload Amazon's
                                label file to fill the list with its quantities.
                            </p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[820px] text-sm">
                                    <thead>
                                        <tr className="text-muted-foreground text-left text-xs">
                                            <th className="px-1 py-1.5 font-medium">
                                                Amazon code
                                            </th>
                                            <th className="px-1 py-1.5 font-medium">
                                                Product name with ml
                                            </th>
                                            <th className="px-1 py-1.5 font-medium">
                                                MRP (₹)
                                            </th>
                                            <th className="px-1 py-1.5 font-medium">
                                                MFG
                                            </th>
                                            <th className="px-1 py-1.5 font-medium">
                                                EXP
                                            </th>
                                            <th className="px-1 py-1.5 font-medium">
                                                Labels
                                            </th>
                                            <th />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r, i) => (
                                            <tr
                                                key={r.key}
                                                onFocus={() =>
                                                    setFocused(r.key)
                                                }
                                                className={cn(
                                                    'align-top',
                                                    shown?.key === r.key &&
                                                        'bg-accent/50',
                                                )}
                                            >
                                                <td className="w-36 p-1">
                                                    <Input
                                                        id={`az-code-${r.key}`}
                                                        aria-label="Amazon code"
                                                        className="font-mono"
                                                        placeholder="X00…"
                                                        value={r.code}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'code',
                                                                e.target.value.toUpperCase(),
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td className="p-1">
                                                    <Input
                                                        id={`az-name-${r.key}`}
                                                        aria-label="Product name with ml"
                                                        placeholder="Rahat Rooh … 300ml"
                                                        maxLength={120}
                                                        value={r.name}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'name',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                    {problems[i] && (
                                                        <p className="mt-1 text-xs text-red-700 dark:text-red-300">
                                                            {problems[i]}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="w-24 p-1">
                                                    <Input
                                                        id={`az-mrp-${r.key}`}
                                                        aria-label="MRP"
                                                        inputMode="decimal"
                                                        value={r.mrp}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'mrp',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td className="w-40 p-1">
                                                    <Input
                                                        id={`az-mfg-${r.key}`}
                                                        aria-label="Manufacturing date"
                                                        type="month"
                                                        value={r.mfg}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'mfg',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td className="w-40 p-1">
                                                    <Input
                                                        id={`az-exp-${r.key}`}
                                                        aria-label="Expiry date"
                                                        type="month"
                                                        value={r.exp}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'exp',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td className="w-24 p-1">
                                                    <Input
                                                        id={`az-copies-${r.key}`}
                                                        aria-label="Number of labels"
                                                        type="number"
                                                        min={1}
                                                        max={most}
                                                        value={r.copies}
                                                        onChange={(e) =>
                                                            change(
                                                                r.key,
                                                                'copies',
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td className="w-10 p-1">
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={`Remove ${r.name || 'this row'}`}
                                                        onClick={() =>
                                                            setRows((all) =>
                                                                all.filter(
                                                                    (x) =>
                                                                        x.key !==
                                                                        r.key,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}

                        {shown && (
                            <div className="bg-muted/40 flex flex-col items-center gap-2 overflow-x-auto rounded-xl p-4">
                                <div
                                    className="flex shadow"
                                    style={{ width: '100mm' }}
                                >
                                    <AmazonLabel
                                        row={shown}
                                        bars={barCache[shownCode] ?? null}
                                    />
                                    <div className="border-l border-dashed border-neutral-300" />
                                    <AmazonLabel
                                        row={shown}
                                        bars={barCache[shownCode] ?? null}
                                    />
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    Shown at actual size: each label 50 × 25 mm,
                                    two side by side on a 100 × 25 mm row. Click
                                    a row to see its label.
                                </p>
                            </div>
                        )}

                        {rows.length > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <p className="text-sm font-medium">
                                    {total} label(s) of {rows.length} product(s)
                                    · {Math.ceil(total / 2)} row(s) of the roll
                                    {rows.length > lines &&
                                        ` · at most ${lines} products in one file`}
                                </p>
                                {can.print && (
                                    <div className="flex flex-col items-end gap-1">
                                        <Button
                                            asChild
                                            disabled={
                                                !canPrint || rows.length > lines
                                            }
                                        >
                                            <a
                                                href={
                                                    canPrint &&
                                                    rows.length <= lines
                                                        ? printUrl
                                                        : undefined
                                                }
                                                target="_blank"
                                                rel="noopener"
                                                aria-disabled={
                                                    !canPrint ||
                                                    rows.length > lines
                                                }
                                            >
                                                <Printer className="size-4" />
                                                Print {total} label(s)
                                            </a>
                                        </Button>
                                        <p className="text-muted-foreground text-xs">
                                            {firstProblem ??
                                                'Opens a PDF at the exact label size. Print it at 100% (actual size), not "fit to page".'}
                                        </p>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </section>

                <section className="bg-card overflow-hidden rounded-2xl border">
                    <div className="flex items-center justify-between gap-2 border-b px-4 py-3">
                        <div>
                            <h2 className="text-sm font-semibold">
                                Products on file
                            </h2>
                            <p className="text-muted-foreground text-xs">
                                Kept once, so their name, code and MRP need not
                                be typed each time.
                            </p>
                        </div>
                        {can.manage && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setEditing('new');
                                    form.clearErrors();
                                    form.setData({ ...blank });
                                }}
                            >
                                <Plus className="size-4" />
                                Add product
                            </Button>
                        )}
                    </div>
                    <ul>
                        {products.map((p) => (
                            <li
                                key={p.id}
                                className="flex flex-wrap items-center justify-between gap-2 border-b px-4 py-2.5 last:border-0"
                            >
                                <span className="min-w-0">
                                    <span
                                        className={cn(
                                            'block font-medium',
                                            !p.is_active &&
                                                'text-muted-foreground line-through',
                                        )}
                                    >
                                        {p.product_name}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        Amazon code{' '}
                                        <span className="font-mono">
                                            {p.fnsku}
                                        </span>
                                        {p.seller_sku
                                            ? ` · SKU ${p.seller_sku}`
                                            : ''}{' '}
                                        · ₹{p.mrp}
                                    </span>
                                </span>
                                <span className="flex gap-2">
                                    {p.is_active && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => addProduct(p)}
                                        >
                                            Add to print list
                                        </Button>
                                    )}
                                    {can.manage && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => edit(p)}
                                        >
                                            Change
                                        </Button>
                                    )}
                                </span>
                            </li>
                        ))}
                        {products.length === 0 && (
                            <li className="text-muted-foreground px-4 py-6 text-center text-sm">
                                No products on file yet.
                            </li>
                        )}
                    </ul>

                    {can.manage && editing !== null && (
                        <form
                            onSubmit={save}
                            className="grid gap-3 border-t p-4 sm:grid-cols-2"
                        >
                            <h3 className="text-sm font-semibold sm:col-span-2">
                                {editing === 'new'
                                    ? 'New product'
                                    : 'Change product'}
                            </h3>
                            {(
                                [
                                    [
                                        'product_name',
                                        'Product name with ml (as it prints)',
                                        true,
                                    ],
                                    ['fnsku', 'Amazon code (FNSKU)', false],
                                    ['mrp', 'MRP (₹)', false],
                                    ['seller_sku', 'Seller SKU', true],
                                ] as const
                            ).map(([key, label, wide]) => (
                                <div
                                    key={key}
                                    className={cn(
                                        'grid gap-1',
                                        wide && 'sm:col-span-2',
                                    )}
                                >
                                    <Label htmlFor={`azp-${key}`}>
                                        {label}
                                    </Label>
                                    <Input
                                        id={`azp-${key}`}
                                        value={form.data[key]}
                                        inputMode={
                                            key === 'mrp'
                                                ? 'decimal'
                                                : undefined
                                        }
                                        onChange={(e) =>
                                            form.setData(key, e.target.value)
                                        }
                                    />
                                    <InputError message={form.errors[key]} />
                                </div>
                            ))}
                            {editing !== 'new' && (
                                <label className="flex items-center gap-2 text-sm sm:col-span-2">
                                    <input
                                        type="checkbox"
                                        checked={form.data.is_active}
                                        onChange={(e) =>
                                            form.setData(
                                                'is_active',
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    Still sent to Amazon
                                </label>
                            )}
                            <div className="flex gap-2 sm:col-span-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {editing === 'new'
                                        ? 'Add product'
                                        : 'Save product'}
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => setEditing(null)}
                                >
                                    Cancel
                                </Button>
                            </div>
                        </form>
                    )}
                </section>
            </div>
        </>
    );
}

AmazonLabels.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Amazon Labels', href: labelsIndex() },
    ],
};
