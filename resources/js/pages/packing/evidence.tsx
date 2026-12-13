import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { badgeFor, duration, when } from '@/lib/packing';
import { dashboard as packingDashboard } from '@/routes/packing';
import {
    index as evidenceIndex,
    show as evidenceShow,
} from '@/routes/packing/evidence';

type Option = { value: string; label: string };

export type SessionRow = {
    uuid: string;
    shipment_id: number;
    order_number: string | null;
    awb: string | null;
    marketplace: string | null;
    store: string | null;
    station: string | null;
    packer: string | null;
    employee_code: string | null;
    state: string;
    state_label: string;
    verification: string;
    verification_label: string;
    tone: string;
    evidence_status: string;
    evidence_label: string;
    ai_status: string;
    wrong_scans: number;
    excess_scans: number;
    discrepancies: string[];
    started_at: string;
    sealed_at: string | null;
    seconds: number | null;
    files: number | null;
    disputed: boolean;
    dispute_open: boolean;
};

type Filters = {
    q: string;
    from: string;
    to: string;
    packer: string;
    store: string;
    marketplace: string;
    verification: string;
    disputed: boolean;
    all: boolean;
};

type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
};

export default function PackingEvidence({
    sessions,
    filters,
    options,
}: {
    sessions: Paginated<SessionRow>;
    filters: Filters;
    options: {
        packers: Option[];
        stores: Option[];
        marketplaces: Option[];
        verifications: Option[];
    };
}) {
    const [f, setF] = useState<Filters>(filters);

    const apply = (next: Partial<Filters> = {}) => {
        const merged = { ...f, ...next };
        setF(merged);
        const query: Record<string, string> = {};
        Object.entries(merged).forEach(([k, v]) => {
            if (v === true) {
                query[k] = '1';
            } else if (typeof v === 'string' && v !== '') {
                query[k] = v;
            }
        });
        router.get(evidenceIndex().url, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    return (
        <>
            <Head title="Packing evidence" />
            <div className="space-y-4">
                <PageHeader
                    title="Packing evidence"
                    description="Every parcel packed at a camera table: who packed it, what was scanned, the video and photos. Search by order or AWB to answer a complaint."
                    actions={
                        <Button variant="outline" asChild>
                            <Link href={packingDashboard()}>Dashboard</Link>
                        </Button>
                    }
                />

                <Card>
                    <CardContent className="grid gap-3 pt-6 md:grid-cols-4">
                        <form
                            className="flex gap-2 md:col-span-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                apply();
                            }}
                        >
                            <Input
                                autoFocus
                                placeholder="Order ID or AWB (searches all dates)"
                                value={f.q}
                                onChange={(e) =>
                                    setF({ ...f, q: e.target.value })
                                }
                            />
                            <Button type="submit">
                                <Search className="size-4" /> Find
                            </Button>
                        </form>
                        <Input
                            type="date"
                            value={f.from}
                            onChange={(e) => apply({ from: e.target.value })}
                        />
                        <Input
                            type="date"
                            value={f.to}
                            onChange={(e) => apply({ to: e.target.value })}
                        />
                        <SearchableSelect
                            value={f.packer}
                            onValueChange={(v) => apply({ packer: v })}
                            options={options.packers}
                            placeholder="Every packer"
                            clearable
                        />
                        <SearchableSelect
                            value={f.store}
                            onValueChange={(v) => apply({ store: v })}
                            options={options.stores}
                            placeholder="Every warehouse"
                            clearable
                        />
                        <SearchableSelect
                            value={f.marketplace}
                            onValueChange={(v) => apply({ marketplace: v })}
                            options={options.marketplaces}
                            placeholder="Every marketplace"
                            clearable
                        />
                        <SearchableSelect
                            value={f.verification}
                            onValueChange={(v) => apply({ verification: v })}
                            options={options.verifications}
                            placeholder="Any result"
                            clearable
                        />
                        <div className="flex items-center gap-4 md:col-span-4">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={f.disputed}
                                    onCheckedChange={(v) =>
                                        apply({ disputed: v === true })
                                    }
                                />
                                Complaints only
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={f.all}
                                    onCheckedChange={(v) =>
                                        apply({ all: v === true })
                                    }
                                />
                                Include stopped packings
                            </label>
                            <Label className="text-muted-foreground ml-auto text-xs font-normal">
                                {sessions.total} found
                            </Label>
                        </div>
                    </CardContent>
                </Card>

                <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-muted-foreground text-left text-xs">
                            <tr>
                                <th className="px-3 py-2">Order / AWB</th>
                                <th className="px-3 py-2">Packed</th>
                                <th className="px-3 py-2">Packer</th>
                                <th className="px-3 py-2">Table</th>
                                <th className="px-3 py-2">Result</th>
                                <th className="px-3 py-2">Evidence</th>
                                <th className="px-3 py-2">Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            {sessions.data.length === 0 && (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="text-muted-foreground px-3 py-8 text-center"
                                    >
                                        Nothing packed at a camera table for
                                        this search.
                                    </td>
                                </tr>
                            )}
                            {sessions.data.map((s) => (
                                <tr
                                    key={s.uuid}
                                    className="hover:bg-muted/40 cursor-pointer border-t"
                                    onClick={() =>
                                        router.visit(evidenceShow(s.uuid).url)
                                    }
                                >
                                    <td className="px-3 py-2">
                                        <div className="font-medium">
                                            {s.order_number ?? '—'}
                                        </div>
                                        <div className="text-muted-foreground font-mono text-xs">
                                            {s.awb ?? '—'}
                                            {s.marketplace &&
                                                ` · ${s.marketplace}`}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {when(s.sealed_at ?? s.started_at)}
                                    </td>
                                    <td className="px-3 py-2">
                                        {s.packer ?? '—'}
                                        {s.employee_code && (
                                            <span className="text-muted-foreground text-xs">
                                                {' '}
                                                ({s.employee_code})
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {s.station ?? '—'}
                                        <div className="text-muted-foreground">
                                            {s.store}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2">
                                        <div className="flex flex-wrap gap-1">
                                            <StatusBadge
                                                variant={badgeFor(s.tone)}
                                            >
                                                {s.verification_label}
                                            </StatusBadge>
                                            {s.dispute_open && (
                                                <StatusBadge variant="destructive">
                                                    Complaint
                                                </StatusBadge>
                                            )}
                                            {s.wrong_scans + s.excess_scans >
                                                0 && (
                                                <StatusBadge variant="warning">
                                                    {s.wrong_scans +
                                                        s.excess_scans}{' '}
                                                    stopped scan
                                                    {s.wrong_scans +
                                                        s.excess_scans >
                                                    1
                                                        ? 's'
                                                        : ''}
                                                </StatusBadge>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {s.evidence_label}
                                        {s.files !== null && (
                                            <div className="text-muted-foreground">
                                                {s.files} file
                                                {s.files === 1 ? '' : 's'}
                                            </div>
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {duration(s.seconds)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                {sessions.links.length > 3 && (
                    <div className="flex flex-wrap gap-1">
                        {sessions.links.map((l, i) => (
                            <Button
                                key={i}
                                size="sm"
                                variant={l.active ? 'default' : 'outline'}
                                disabled={!l.url}
                                onClick={() =>
                                    l.url &&
                                    router.visit(l.url, {
                                        preserveScroll: true,
                                    })
                                }
                            >
                                <span
                                    dangerouslySetInnerHTML={{
                                        __html: l.label,
                                    }}
                                />
                            </Button>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
