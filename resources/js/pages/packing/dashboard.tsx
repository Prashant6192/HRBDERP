import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { duration, healthVariant, when } from '@/lib/packing';
import { dashboard as dashboardRoute } from '@/routes/packing';
import { live as liveRoute } from '@/routes/packing/dashboard';
import { index as evidenceIndex } from '@/routes/packing/evidence';

type Totals = {
    packed: number;
    verified: number;
    accuracy: number | null;
    verified_rate: number | null;
    avg_seconds: number | null;
    wrong_scans: number;
    excess_scans: number;
    ai_flags: number;
    missing_evidence: number;
    awaiting_evidence: number;
    needs_review: number;
    failed: number;
    complaints: number;
    open_complaints: number;
    overrides: number;
};

type Packer = {
    id: number;
    name: string | null;
    employee_code: string | null;
    packed: number;
    verified: number;
    accuracy: number | null;
    wrong: number;
    excess: number;
    held: number;
    avg_seconds: number | null;
};

type LiveStation = {
    id: number;
    code: string;
    name: string;
    store: string | null;
    require_evidence: boolean;
    agent: {
        name: string;
        online: boolean;
        last_seen_at: string | null;
    } | null;
    cameras: {
        id: number;
        name: string;
        health: string;
        health_label: string;
        error: string | null;
        resolution: string | null;
    }[];
    packing: { order: string; packer: string | null; since: string } | null;
};

export default function PackingDashboard({
    totals,
    packers,
    days,
    stations,
    filters,
    stores,
}: {
    totals: Totals;
    packers: Packer[];
    days: { day: string; packed: number; verified: number }[];
    stations: LiveStation[];
    filters: { from: string; to: string; store: string };
    stores: { value: string; label: string }[];
}) {
    const [live, setLive] = useState(stations);

    useEffect(() => setLive(stations), [stations]);

    // Table and camera lights refresh on their own.
    useEffect(() => {
        const t = window.setInterval(async () => {
            try {
                const r = await fetch(liveRoute().url, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });

                if (r.ok) {
                    const body = (await r.json()) as {
                        stations: LiveStation[];
                    };
                    setLive(
                        filters.store
                            ? body.stations.filter((s) =>
                                  stations.some((x) => x.id === s.id),
                              )
                            : body.stations,
                    );
                }
            } catch {
                // Keep the last known lights.
            }
        }, 10_000);

        return () => window.clearInterval(t);
    }, [filters.store, stations]);

    const go = (next: Partial<typeof filters>) =>
        router.get(
            dashboardRoute().url,
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, v]) => v !== '',
                ),
            ),
            { preserveScroll: true, preserveState: true, replace: true },
        );

    const evidence = (query: Record<string, string>) =>
        evidenceIndex({
            query: {
                from: filters.from,
                to: filters.to,
                ...(filters.store ? { store: filters.store } : {}),
                ...query,
            },
        });

    const maxDay = Math.max(1, ...days.map((d) => d.packed));

    return (
        <>
            <Head title="Packing dashboard" />
            <div className="space-y-4">
                <PageHeader
                    title="Packing dashboard"
                    description="Parcels packed at camera tables, how many were verified, and who packed them."
                    actions={
                        <>
                            <Input
                                type="date"
                                className="w-40"
                                value={filters.from}
                                onChange={(e) => go({ from: e.target.value })}
                            />
                            <Input
                                type="date"
                                className="w-40"
                                value={filters.to}
                                onChange={(e) => go({ to: e.target.value })}
                            />
                            <div className="w-48">
                                <SearchableSelect
                                    value={filters.store}
                                    onValueChange={(v) => go({ store: v })}
                                    options={stores}
                                    placeholder="Every warehouse"
                                    clearable
                                />
                            </div>
                            <Button variant="outline" asChild>
                                <Link href={evidenceIndex()}>Evidence</Link>
                            </Button>
                        </>
                    }
                />

                <div className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
                    <Tile label="Packed" value={totals.packed} />
                    <Tile
                        label="Verified"
                        value={totals.verified}
                        sub={
                            totals.verified_rate !== null
                                ? `${totals.verified_rate}%`
                                : undefined
                        }
                        href={evidence({ verification: 'verified' }).url}
                    />
                    <Tile
                        label="Packing accuracy"
                        value={
                            totals.accuracy !== null
                                ? `${totals.accuracy}%`
                                : '—'
                        }
                        sub="no wrong or extra scan"
                    />
                    <Tile
                        label="Average packing time"
                        value={duration(totals.avg_seconds)}
                    />
                    <Tile
                        label="Wrong scans stopped"
                        value={totals.wrong_scans}
                        sub={`${totals.excess_scans} extra pieces`}
                        warn={totals.wrong_scans + totals.excess_scans > 0}
                    />
                    <Tile
                        label="Needs review"
                        value={totals.needs_review}
                        warn={totals.needs_review > 0}
                        href={evidence({ verification: 'needs_review' }).url}
                    />
                    <Tile
                        label="Failed"
                        value={totals.failed}
                        warn={totals.failed > 0}
                        href={evidence({ verification: 'failed' }).url}
                    />
                    <Tile
                        label="Missing evidence"
                        value={totals.missing_evidence}
                        sub={`${totals.awaiting_evidence} still uploading`}
                        warn={totals.missing_evidence > 0}
                    />
                    <Tile
                        label="Visual check flags"
                        value={totals.ai_flags}
                        warn={totals.ai_flags > 0}
                    />
                    <Tile
                        label="Complaints"
                        value={totals.complaints}
                        sub={`${totals.open_complaints} open`}
                        warn={totals.open_complaints > 0}
                        href={evidence({ disputed: '1' }).url}
                    />
                    <Tile
                        label="Supervisor overrides"
                        value={totals.overrides}
                        href={evidence({ verification: 'overridden' }).url}
                    />
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Tables and cameras now
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {live.length === 0 && (
                            <p className="text-muted-foreground text-sm">
                                No packing tables set up.
                            </p>
                        )}
                        {live.map((s) => (
                            <div
                                key={s.id}
                                className="space-y-2 rounded-md border p-3"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-medium">
                                        {s.name}{' '}
                                        <span className="text-muted-foreground font-mono text-xs">
                                            {s.code}
                                        </span>
                                    </span>
                                    <StatusBadge
                                        variant={
                                            s.agent?.online
                                                ? 'success'
                                                : 'destructive'
                                        }
                                    >
                                        {s.agent
                                            ? s.agent.online
                                                ? 'Recorder on'
                                                : 'Recorder off'
                                            : 'No recorder'}
                                    </StatusBadge>
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    {s.cameras.map((c) => (
                                        <StatusBadge
                                            key={c.id}
                                            variant={healthVariant(c.health)}
                                        >
                                            {c.name}: {c.health_label}
                                        </StatusBadge>
                                    ))}
                                    {s.cameras.length === 0 && (
                                        <StatusBadge variant="warning">
                                            No camera
                                        </StatusBadge>
                                    )}
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    {s.packing
                                        ? `Packing ${s.packing.order} · ${s.packing.packer ?? ''} since ${when(s.packing.since)}`
                                        : 'Free'}
                                    {s.store && ` · ${s.store}`}
                                </p>
                            </div>
                        ))}
                    </CardContent>
                </Card>

                <div className="grid gap-4 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle className="text-base">Packers</CardTitle>
                        </CardHeader>
                        <CardContent className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead className="text-muted-foreground text-left text-xs">
                                    <tr>
                                        <th className="py-1">Packer</th>
                                        <th className="py-1 text-right">
                                            Packed
                                        </th>
                                        <th className="py-1 text-right">
                                            Verified
                                        </th>
                                        <th className="py-1 text-right">
                                            Accuracy
                                        </th>
                                        <th className="py-1 text-right">
                                            Wrong
                                        </th>
                                        <th className="py-1 text-right">
                                            Extra
                                        </th>
                                        <th className="py-1 text-right">
                                            Held
                                        </th>
                                        <th className="py-1 text-right">
                                            Avg time
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {packers.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={8}
                                                className="text-muted-foreground py-4 text-center"
                                            >
                                                Nothing packed in these days.
                                            </td>
                                        </tr>
                                    )}
                                    {packers.map((p) => (
                                        <tr key={p.id} className="border-t">
                                            <td className="py-1.5">
                                                <Link
                                                    href={
                                                        evidence({
                                                            packer: String(
                                                                p.id,
                                                            ),
                                                        }).url
                                                    }
                                                    className="hover:underline"
                                                >
                                                    {p.name ?? '—'}
                                                </Link>
                                                {p.employee_code && (
                                                    <span className="text-muted-foreground text-xs">
                                                        {' '}
                                                        ({p.employee_code})
                                                    </span>
                                                )}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.packed}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.verified}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.accuracy !== null
                                                    ? `${p.accuracy}%`
                                                    : '—'}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.wrong}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.excess}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {p.held}
                                            </td>
                                            <td className="py-1.5 text-right">
                                                {duration(p.avg_seconds)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">By day</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-1.5">
                            {days.length === 0 && (
                                <p className="text-muted-foreground text-sm">
                                    No packing yet.
                                </p>
                            )}
                            {days.map((d) => (
                                <div
                                    key={d.day}
                                    className="grid grid-cols-[5rem_1fr_4rem] items-center gap-2 text-xs"
                                >
                                    <span className="text-muted-foreground">
                                        {new Date(
                                            `${d.day}T00:00:00`,
                                        ).toLocaleDateString('en-IN', {
                                            day: '2-digit',
                                            month: 'short',
                                        })}
                                    </span>
                                    <div className="bg-muted h-3 overflow-hidden rounded">
                                        <div
                                            className="h-full rounded bg-emerald-500"
                                            style={{
                                                width: `${(d.verified / maxDay) * 100}%`,
                                            }}
                                            title={`${d.verified} verified`}
                                        />
                                    </div>
                                    <span className="text-right tabular-nums">
                                        {d.verified}/{d.packed}
                                    </span>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

function Tile({
    label,
    value,
    sub,
    warn,
    href,
}: {
    label: string;
    value: number | string;
    sub?: string;
    warn?: boolean;
    href?: string;
}) {
    const body = (
        <Card className={warn ? 'h-full border-amber-500/50' : 'h-full'}>
            <CardContent className="space-y-0.5 p-4">
                <p className="text-muted-foreground text-xs">{label}</p>
                <p className="text-2xl font-semibold tabular-nums">{value}</p>
                {sub && <p className="text-muted-foreground text-xs">{sub}</p>}
            </CardContent>
        </Card>
    );

    return href ? (
        <Link href={href} className="block">
            {body}
        </Link>
    ) : (
        body
    );
}
