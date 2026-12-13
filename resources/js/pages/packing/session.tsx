import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Download,
    FileCheck2,
    Image as ImageIcon,
    ShieldAlert,
} from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { bytes, badgeFor, duration, EVENT_LABELS, when } from '@/lib/packing';
import { override as overrideRoute } from '@/routes/packing';
import {
    dispute as disputeRoute,
    index as evidenceIndex,
    download as packageRoute,
    resolve as resolveRoute,
    review as reviewRoute,
    show as evidenceShow,
    verify as verifyRoute,
} from '@/routes/packing/evidence';
import type { SessionRow } from './evidence';

type Detail = SessionRow & {
    courier: string | null;
    brand: string | null;
    shipment_status: string | null;
    expected: {
        item_id: number;
        name: string;
        pieces: number;
        scanned: number;
        by_eye: boolean;
    }[];
    label_code: string | null;
    label_matches: boolean | null;
    weight: { expected: number | null; actual: number | null };
    ai: {
        status: string;
        label: string;
        confidence: number | null;
        findings: string[];
        details: unknown;
    };
    all_in_at: string | null;
    ended_at: string | null;
    end_reason: string | null;
    review: { by: string | null; at: string; note: string } | null;
    dispute: {
        by: string | null;
        at: string;
        note: string;
        resolved_at: string | null;
        resolution: string | null;
    } | null;
    overrides: { by: string | null; at: string; reason: string }[];
    evidence_expires_at: string | null;
    evidence_purged_at: string | null;
    chain_break: number | null;
    held: string | null;
};

type FileRow = {
    id: number;
    kind: string;
    label: string;
    camera: string | null;
    mime: string;
    bytes: number;
    sha256: string;
    duration_ms: number | null;
    started_at: string | null;
    ended_at: string | null;
    gaps: { from_ms: number; to_ms: number }[] | null;
    purged: boolean;
    url: string | null;
};

type EventRow = {
    seq: number;
    type: string;
    at: string;
    by: string | null;
    item_id: number | null;
    code: string | null;
    data: Record<string, unknown> | null;
    hash: string;
};

export default function PackingSessionPage({
    session,
    files,
    events,
    others,
    can,
}: {
    session: Detail;
    files: FileRow[];
    events: EventRow[];
    others: {
        uuid: string;
        state: string;
        started_at: string;
        verification: string;
    }[];
    can: {
        download: boolean;
        override: boolean;
        review: boolean;
        dispute: boolean;
    };
}) {
    const videos = files.filter((f) => f.kind === 'video');
    const photos = files.filter((f) => f.kind !== 'video');
    const [video, setVideo] = useState<FileRow | null>(videos[0] ?? null);

    return (
        <>
            <Head
                title={`Packing ${session.order_number ?? session.awb ?? ''}`}
            />
            <div className="space-y-4">
                <PageHeader
                    title={`${session.order_number ?? '—'} · ${session.awb ?? '—'}`}
                    description={[
                        session.marketplace,
                        session.brand,
                        session.courier,
                        session.store,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link href={evidenceIndex()}>All evidence</Link>
                            </Button>
                            <Button
                                variant="outline"
                                onClick={() =>
                                    router.post(
                                        verifyRoute(session.uuid).url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <FileCheck2 className="size-4" /> Check files
                            </Button>
                            {can.download && (
                                <Button asChild>
                                    <a href={packageRoute(session.uuid).url}>
                                        <Download className="size-4" /> Download
                                        evidence
                                    </a>
                                </Button>
                            )}
                        </>
                    }
                />

                <div className="flex flex-wrap gap-2">
                    <StatusBadge variant={badgeFor(session.tone)}>
                        {session.verification_label}
                    </StatusBadge>
                    <StatusBadge>{session.evidence_label}</StatusBadge>
                    {session.ai.status !== 'off' && (
                        <StatusBadge
                            variant={
                                session.ai.status === 'passed'
                                    ? 'success'
                                    : session.ai.status === 'pending'
                                      ? 'info'
                                      : 'warning'
                            }
                        >
                            Visual check: {session.ai.label}
                            {session.ai.confidence !== null &&
                                ` (${Math.round(session.ai.confidence * 100)}%)`}
                        </StatusBadge>
                    )}
                    {session.dispute && !session.dispute.resolved_at && (
                        <StatusBadge variant="destructive">
                            Complaint open
                        </StatusBadge>
                    )}
                    {session.chain_break !== null && (
                        <StatusBadge variant="destructive">
                            Record broken at step {session.chain_break}
                        </StatusBadge>
                    )}
                </div>

                {session.held && (
                    <HeldCard
                        reason={session.held}
                        canOverride={can.override}
                        shipmentId={session.shipment_id}
                    />
                )}

                {session.discrepancies.length > 0 && (
                    <Card className="border-amber-500/50">
                        <CardContent className="pt-6 text-sm">
                            <p className="mb-1 font-medium">Needs attention</p>
                            <ul className="list-disc pl-5">
                                {session.discrepancies.map((d, i) => (
                                    <li key={i}>{d}</li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                <div className="grid gap-4 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle className="text-base">Video</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {videos.length === 0 && (
                                <p className="text-muted-foreground text-sm">
                                    {session.evidence_purged_at
                                        ? `Removed ${when(session.evidence_purged_at)} after the keeping period.`
                                        : 'No video yet. The recording service sends it a minute or two after sealing.'}
                                </p>
                            )}
                            {video && video.url && (
                                <video
                                    key={video.id}
                                    src={video.url}
                                    controls
                                    preload="metadata"
                                    className="w-full rounded-md bg-black"
                                />
                            )}
                            {videos.length > 1 && (
                                <div className="flex gap-2">
                                    {videos.map((v) => (
                                        <Button
                                            key={v.id}
                                            size="sm"
                                            variant={
                                                v.id === video?.id
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                            onClick={() => setVideo(v)}
                                        >
                                            {v.camera ?? v.label}
                                        </Button>
                                    ))}
                                </div>
                            )}
                            {video?.gaps && video.gaps.length > 0 && (
                                <p className="text-xs text-amber-700">
                                    The recording has {video.gaps.length} gap
                                    {video.gaps.length > 1 ? 's' : ''} (camera
                                    or network dropped).
                                </p>
                            )}
                            {photos.length > 0 && (
                                <div className="grid grid-cols-2 gap-2 md:grid-cols-3">
                                    {photos.map((p) => (
                                        <a
                                            key={p.id}
                                            href={p.url ?? undefined}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="group block"
                                        >
                                            {p.url ? (
                                                <img
                                                    src={p.url}
                                                    alt={p.label}
                                                    className="aspect-video w-full rounded-md border object-cover"
                                                />
                                            ) : (
                                                <div className="bg-muted flex aspect-video items-center justify-center rounded-md">
                                                    <ImageIcon className="text-muted-foreground size-6" />
                                                </div>
                                            )}
                                            <p className="text-muted-foreground mt-1 text-xs">
                                                {p.label}
                                                {p.camera && ` · ${p.camera}`}
                                            </p>
                                        </a>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Packing</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-1 text-sm">
                            <Fact k="Packer">
                                {session.packer ?? '—'}
                                {session.employee_code &&
                                    ` (${session.employee_code})`}
                            </Fact>
                            <Fact k="Table">{session.station ?? '—'}</Fact>
                            <Fact k="Started">{when(session.started_at)}</Fact>
                            <Fact k="Everything in">
                                {when(session.all_in_at)}
                            </Fact>
                            <Fact k="Sealed">{when(session.sealed_at)}</Fact>
                            <Fact k="Time taken">
                                {duration(session.seconds)}
                            </Fact>
                            <Fact k="Label scanned">
                                <span className="font-mono">
                                    {session.label_code ?? '—'}
                                </span>
                                {session.label_matches === false &&
                                    ' (did not match)'}
                            </Fact>
                            <Fact k="Weight">
                                {session.weight.actual
                                    ? `${session.weight.actual} g`
                                    : '—'}
                                {session.weight.expected &&
                                    ` (expected ${session.weight.expected} g)`}
                            </Fact>
                            <Fact k="Wrong scans stopped">
                                {session.wrong_scans}
                            </Fact>
                            <Fact k="Extra pieces stopped">
                                {session.excess_scans}
                            </Fact>
                            <Fact k="Parcel now">
                                {session.shipment_status ?? '—'}
                            </Fact>
                            <Fact k="Evidence kept until">
                                {session.dispute_open
                                    ? 'complaint settled'
                                    : when(session.evidence_expires_at)}
                            </Fact>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Products: expected and scanned
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <table className="w-full text-sm">
                            <thead className="text-muted-foreground text-left text-xs">
                                <tr>
                                    <th className="py-1">Product</th>
                                    <th className="py-1 text-right">
                                        Expected
                                    </th>
                                    <th className="py-1 text-right">Scanned</th>
                                </tr>
                            </thead>
                            <tbody>
                                {session.expected.map((r) => (
                                    <tr key={r.item_id} className="border-t">
                                        <td className="py-1.5">
                                            {r.name}
                                            {r.by_eye && (
                                                <span className="text-muted-foreground text-xs">
                                                    {' '}
                                                    (checked by eye)
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-1.5 text-right">
                                            {r.pieces}
                                        </td>
                                        <td
                                            className={
                                                r.scanned === r.pieces ||
                                                r.by_eye
                                                    ? 'py-1.5 text-right text-emerald-700'
                                                    : 'py-1.5 text-right text-red-600'
                                            }
                                        >
                                            {r.by_eye ? '✓' : r.scanned}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {session.ai.findings.length > 0 && (
                            <div className="mt-3 text-sm">
                                <p className="font-medium">
                                    Visual check found
                                </p>
                                <ul className="list-disc pl-5">
                                    {session.ai.findings.map((f, i) => (
                                        <li key={i}>{f}</li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Supervision session={session} can={can} />
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Files</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2 text-xs">
                            {files.length === 0 && (
                                <p className="text-muted-foreground">None.</p>
                            )}
                            {files.map((f) => (
                                <div key={f.id} className="rounded border p-2">
                                    <div className="flex justify-between gap-2">
                                        <span className="font-medium">
                                            {f.label}
                                            {f.camera && ` · ${f.camera}`}
                                        </span>
                                        <span>
                                            {f.purged
                                                ? 'removed'
                                                : bytes(f.bytes)}
                                            {f.duration_ms &&
                                                ` · ${duration(f.duration_ms / 1000)}`}
                                        </span>
                                    </div>
                                    <div className="text-muted-foreground font-mono break-all">
                                        SHA-256 {f.sha256}
                                    </div>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Every step (cannot be changed)
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ol className="space-y-1 text-sm">
                            {events.map((e) => (
                                <li
                                    key={e.seq}
                                    className="grid grid-cols-[3rem_9rem_1fr] gap-2 border-b py-1 last:border-0"
                                >
                                    <span className="text-muted-foreground font-mono text-xs">
                                        #{e.seq}
                                    </span>
                                    <span className="text-muted-foreground text-xs">
                                        {when(e.at)}
                                    </span>
                                    <span>
                                        {EVENT_LABELS[e.type] ?? e.type}
                                        {e.code && (
                                            <span className="text-muted-foreground font-mono text-xs">
                                                {' '}
                                                {e.code}
                                            </span>
                                        )}
                                        {e.by && (
                                            <span className="text-muted-foreground text-xs">
                                                {' '}
                                                · {e.by}
                                            </span>
                                        )}
                                        {describe(e.data)}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </CardContent>
                </Card>

                {others.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Other packings of this parcel
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-1 text-sm">
                            {others.map((o) => (
                                <Link
                                    key={o.uuid}
                                    href={evidenceShow(o.uuid)}
                                    className="block underline-offset-2 hover:underline"
                                >
                                    {when(o.started_at)} · {o.state} ·{' '}
                                    {o.verification}
                                </Link>
                            ))}
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

function describe(data: Record<string, unknown> | null) {
    if (!data) {
        return null;
    }

    const parts: string[] = [];

    if (typeof data.name === 'string') {
        parts.push(data.name);
    }

    if (typeof data.reason === 'string') {
        parts.push(data.reason);
    }

    if (typeof data.note === 'string') {
        parts.push(data.note);
    }

    if (Array.isArray(data.missing) && data.missing.length) {
        parts.push(`missing: ${data.missing.map(String).join(', ')}`);
    }

    if (typeof data.weight_grams === 'number') {
        parts.push(`${data.weight_grams} g`);
    }

    if (typeof data.of === 'number' && typeof data.pieces === 'number') {
        parts.push(`${data.pieces} of ${data.of}`);
    }

    return parts.length ? (
        <span className="text-muted-foreground block text-xs">
            {parts.join(' · ')}
        </span>
    ) : null;
}

function Fact({ k, children }: { k: string; children: React.ReactNode }) {
    return (
        <div className="flex justify-between gap-3 border-b py-1 last:border-0">
            <span className="text-muted-foreground">{k}</span>
            <span className="text-right">{children}</span>
        </div>
    );
}

function HeldCard({
    reason,
    canOverride,
    shipmentId,
}: {
    reason: string;
    canOverride: boolean;
    shipmentId: number;
}) {
    const form = useForm({ reason: '' });

    return (
        <Card className="border-red-500/50 bg-red-500/5">
            <CardContent className="space-y-3 pt-6 text-sm">
                <p className="flex items-center gap-2 font-medium">
                    <ShieldAlert className="size-4 text-red-600" /> Not allowed
                    to dispatch: {reason}
                </p>
                {canOverride && (
                    <form
                        className="space-y-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(overrideRoute(shipmentId).url, {
                                preserveScroll: true,
                                onSuccess: () => form.reset(),
                            });
                        }}
                    >
                        <Label htmlFor="override-reason">
                            Let it go anyway (supervisor). Your name and reason
                            are kept for good.
                        </Label>
                        <textarea
                            id="override-reason"
                            className="border-input bg-background w-full rounded-md border p-2 text-sm"
                            rows={2}
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            placeholder="Checked the parcel by hand with the order; contents correct."
                        />
                        <InputError message={form.errors.reason} />
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.reason.trim().length < 10
                            }
                        >
                            Let it go
                        </Button>
                    </form>
                )}
            </CardContent>
        </Card>
    );
}

function NoteForm({
    url,
    field,
    label,
    button,
    placeholder,
}: {
    url: string;
    field: 'note' | 'resolution';
    label: string;
    button: string;
    placeholder: string;
}) {
    const form = useForm<Record<string, string>>({ [field]: '' });

    return (
        <form
            className="space-y-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(url, {
                    preserveScroll: true,
                    onSuccess: () => form.reset(),
                });
            }}
        >
            <Label htmlFor={`${field}-${button}`}>{label}</Label>
            <textarea
                id={`${field}-${button}`}
                className="border-input bg-background w-full rounded-md border p-2 text-sm"
                rows={2}
                value={form.data[field]}
                onChange={(e) => form.setData(field, e.target.value)}
                placeholder={placeholder}
            />
            <InputError message={form.errors[field]} />
            <Button
                type="submit"
                variant="outline"
                disabled={form.processing || form.data[field].trim().length < 5}
            >
                {button}
            </Button>
        </form>
    );
}

function Supervision({
    session,
    can,
}: {
    session: Detail;
    can: { review: boolean; dispute: boolean };
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    Review and complaints
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4 text-sm">
                {session.review && (
                    <p>
                        Reviewed by {session.review.by} on{' '}
                        {when(session.review.at)}: {session.review.note}
                    </p>
                )}
                {session.overrides.map((o, i) => (
                    <p key={i}>
                        Let go by {o.by} on {when(o.at)}: {o.reason}
                    </p>
                ))}
                {session.dispute && (
                    <div>
                        <p>
                            Complaint by {session.dispute.by} on{' '}
                            {when(session.dispute.at)}: {session.dispute.note}
                        </p>
                        {session.dispute.resolved_at && (
                            <p className="text-muted-foreground">
                                Settled {when(session.dispute.resolved_at)}:{' '}
                                {session.dispute.resolution}
                            </p>
                        )}
                    </div>
                )}
                {can.review && (
                    <NoteForm
                        url={reviewRoute(session.uuid).url}
                        field="note"
                        label="Watched the video and checked it"
                        button="Mark reviewed"
                        placeholder="Video shows both bottles going in; label matches."
                    />
                )}
                {can.dispute && !session.dispute_open && (
                    <NoteForm
                        url={disputeRoute(session.uuid).url}
                        field="note"
                        label="Customer or marketplace complaint"
                        button="Record complaint"
                        placeholder="Customer says one bottle missing (Amazon case 123…)."
                    />
                )}
                {can.dispute && session.dispute_open && (
                    <NoteForm
                        url={resolveRoute(session.uuid).url}
                        field="resolution"
                        label="How it was settled"
                        button="Settle complaint"
                        placeholder="Sent video to Amazon; claim rejected."
                    />
                )}
                {!can.review && !can.dispute && !session.review && (
                    <p className="text-muted-foreground">Nothing yet.</p>
                )}
            </CardContent>
        </Card>
    );
}
