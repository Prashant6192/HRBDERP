import { Head, router, useForm } from '@inertiajs/react';
import {
    Camera,
    Copy,
    KeyRound,
    Pencil,
    Plus,
    Server,
    Video,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { postJson } from '@/lib/online-orders';
import { healthVariant, when } from '@/lib/packing';
import {
    retention as retentionRoute,
    weights as weightsRoute,
} from '@/routes/packing/setup';
import {
    key as agentKey,
    store as agentStore,
    update as agentUpdate,
} from '@/routes/packing/setup/agents';
import {
    preview as cameraPreview,
    store as cameraStore,
    test as cameraTest,
    update as cameraUpdate,
} from '@/routes/packing/setup/cameras';
import {
    store as stationStore,
    update as stationUpdate,
} from '@/routes/packing/setup/stations';
import { show as commandRoute } from '@/routes/packing/setup/commands';

type Option = { value: string; label: string };

type Agent = {
    id: number;
    name: string;
    facility_id: number | null;
    facility: string | null;
    is_active: boolean;
    online: boolean;
    last_seen_at: string | null;
    version: string | null;
    clock_offset_ms: number | null;
    key_hint: string | null;
    last_ip: string | null;
    status: Record<string, unknown> | null;
};

type CameraRow = {
    id: number;
    name: string;
    role: string;
    model: string | null;
    protocol: string;
    ip_address: string | null;
    rtsp_port: number;
    onvif_port: number | null;
    stream_path: string;
    username: string;
    has_password: boolean;
    serial_number: string | null;
    channel_no: number;
    cloud_app_key: string | null;
    has_cloud_secret: boolean;
    record_audio: boolean;
    parcel_area: { x: number; y: number; w: number; h: number } | null;
    is_active: boolean;
    health: string;
    health_label: string;
    last_error: string | null;
    last_frame_at: string | null;
    resolution: string | null;
    fps: number | null;
    codec: string | null;
    url: string | null;
};

type Station = {
    id: number;
    code: string;
    name: string;
    warehouse_id: number;
    store: string;
    agent_id: number | null;
    agent: string | null;
    is_active: boolean;
    require_evidence: boolean;
    block_when_camera_offline: boolean;
    ai_enabled: boolean;
    weight_check: boolean;
    weight_tolerance_grams: number;
    pre_roll_seconds: number;
    post_roll_seconds: number;
    cameras: CameraRow[];
};

type Props = {
    agents: Agent[];
    stations: Station[];
    stores: Option[];
    facilities: Option[];
    roles: Option[];
    protocols: Option[];
    retention_days: number;
    retention_choices: number[];
    weights: { id: number; code: string; name: string; grams: number | null }[];
    erp_url: string;
    new_key: { agent: string; key: string } | null;
};

export default function PackingSetup(props: Props) {
    const [agentDialog, setAgentDialog] = useState<Agent | 'new' | null>(null);
    const [stationDialog, setStationDialog] = useState<Station | 'new' | null>(
        null,
    );
    const [cameraDialog, setCameraDialog] = useState<{
        station: Station;
        camera: CameraRow | null;
    } | null>(null);
    const [previewing, setPreviewing] = useState<CameraRow | null>(null);

    // Camera health comes from the recording service; refresh it quietly.
    useEffect(() => {
        const t = window.setInterval(
            () =>
                router.reload({
                    only: ['agents', 'stations'],
                }),
            15_000,
        );

        return () => window.clearInterval(t);
    }, []);

    return (
        <>
            <Head title="Packing cameras" />
            <div className="space-y-6">
                <PageHeader
                    title="Packing cameras"
                    description="The recording service at the warehouse, the packing tables, and the cameras over them. Cameras are reached only on the warehouse network; the service sends recordings out to the ERP."
                    actions={
                        <>
                            <Button
                                variant="outline"
                                onClick={() => setAgentDialog('new')}
                            >
                                <Server className="size-4" /> Add recording
                                service
                            </Button>
                            <Button onClick={() => setStationDialog('new')}>
                                <Plus className="size-4" /> Add packing table
                            </Button>
                        </>
                    }
                />

                {props.new_key && (
                    <NewKey value={props.new_key} erpUrl={props.erp_url} />
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Recording services
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-2">
                        {props.agents.length === 0 && (
                            <p className="text-muted-foreground text-sm">
                                None yet. Add one for the computer at the
                                warehouse that will record the cameras.
                            </p>
                        )}
                        {props.agents.map((a) => (
                            <div
                                key={a.id}
                                className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3"
                            >
                                <div className="min-w-0 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-2 font-medium">
                                        {a.name}
                                        <StatusBadge
                                            variant={
                                                !a.is_active
                                                    ? 'muted'
                                                    : a.online
                                                      ? 'success'
                                                      : 'destructive'
                                            }
                                        >
                                            {!a.is_active
                                                ? 'Switched off'
                                                : a.online
                                                  ? 'Connected'
                                                  : 'Not connected'}
                                        </StatusBadge>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {a.facility ?? 'Any site'} · key ending{' '}
                                        {a.key_hint ?? '—'} · last seen{' '}
                                        {when(a.last_seen_at)}
                                        {a.version ? ` · v${a.version}` : ''}
                                        {a.clock_offset_ms !== null &&
                                            Math.abs(a.clock_offset_ms) >
                                                1000 && (
                                                <span className="text-amber-600">
                                                    {' '}
                                                    · clock off by{' '}
                                                    {(
                                                        a.clock_offset_ms / 1000
                                                    ).toFixed(1)}
                                                    s
                                                </span>
                                            )}
                                    </p>
                                </div>
                                <div className="flex gap-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => setAgentDialog(a)}
                                    >
                                        <Pencil className="size-4" /> Edit
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => {
                                            if (
                                                window.confirm(
                                                    `Issue a new key for ${a.name}? The current key stops working at once.`,
                                                )
                                            ) {
                                                router.post(
                                                    agentKey(a.id).url,
                                                    {},
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                    >
                                        <KeyRound className="size-4" /> New key
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>

                {props.stations.length === 0 && (
                    <Card>
                        <CardContent className="text-muted-foreground py-8 text-center text-sm">
                            No packing tables yet. Add one, then add the camera
                            that looks down on it.
                        </CardContent>
                    </Card>
                )}

                {props.stations.map((s) => (
                    <Card key={s.id}>
                        <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3 space-y-0">
                            <div className="space-y-1">
                                <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                                    {s.name}
                                    <span className="text-muted-foreground font-mono text-xs">
                                        {s.code}
                                    </span>
                                    {!s.is_active && (
                                        <StatusBadge>Switched off</StatusBadge>
                                    )}
                                    {s.require_evidence && (
                                        <StatusBadge variant="info">
                                            Evidence required to dispatch
                                        </StatusBadge>
                                    )}
                                </CardTitle>
                                <p className="text-muted-foreground text-xs">
                                    {s.store} · recorded by{' '}
                                    {s.agent ?? 'no service chosen'} ·{' '}
                                    {s.pre_roll_seconds}s before,{' '}
                                    {s.post_roll_seconds}s after
                                    {s.weight_check &&
                                        ` · weighed (±${s.weight_tolerance_grams} g)`}
                                    {s.ai_enabled && ' · visual check on'}
                                    {s.block_when_camera_offline &&
                                        ' · stops when a camera is down'}
                                </p>
                            </div>
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setStationDialog(s)}
                                >
                                    <Pencil className="size-4" /> Edit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        setCameraDialog({
                                            station: s,
                                            camera: null,
                                        })
                                    }
                                >
                                    <Camera className="size-4" /> Add camera
                                </Button>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {s.cameras.length === 0 && (
                                <p className="text-muted-foreground text-sm">
                                    No camera yet.
                                </p>
                            )}
                            {s.cameras.map((c) => (
                                <CameraLine
                                    key={c.id}
                                    camera={c}
                                    onEdit={() =>
                                        setCameraDialog({
                                            station: s,
                                            camera: c,
                                        })
                                    }
                                    onPreview={() => setPreviewing(c)}
                                />
                            ))}
                        </CardContent>
                    </Card>
                ))}

                <Retention
                    days={props.retention_days}
                    choices={props.retention_choices}
                />
                <Weights rows={props.weights} />
            </div>

            {agentDialog && (
                <AgentDialog
                    agent={agentDialog === 'new' ? null : agentDialog}
                    facilities={props.facilities}
                    onClose={() => setAgentDialog(null)}
                />
            )}
            {stationDialog && (
                <StationDialog
                    station={stationDialog === 'new' ? null : stationDialog}
                    stores={props.stores}
                    agents={props.agents}
                    onClose={() => setStationDialog(null)}
                />
            )}
            {cameraDialog && (
                <CameraDialog
                    station={cameraDialog.station}
                    camera={cameraDialog.camera}
                    roles={props.roles}
                    protocols={props.protocols}
                    onClose={() => setCameraDialog(null)}
                />
            )}
            {previewing && (
                <PreviewDialog
                    camera={previewing}
                    onClose={() => setPreviewing(null)}
                />
            )}
        </>
    );
}

function NewKey({
    value,
    erpUrl,
}: {
    value: { agent: string; key: string };
    erpUrl: string;
}) {
    const copy = (text: string) =>
        navigator.clipboard
            .writeText(text)
            .then(() => toast.success('Copied.'))
            .catch(() => toast.error('Could not copy; select it by hand.'));

    return (
        <Card className="border-amber-500/50 bg-amber-500/5">
            <CardContent className="space-y-2 pt-6 text-sm">
                <p className="font-medium">
                    Key for {value.agent}: copy it now, it is not shown again.
                </p>
                <div className="flex items-center gap-2">
                    <code className="bg-muted min-w-0 flex-1 truncate rounded px-2 py-1 font-mono text-xs">
                        {value.key}
                    </code>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => copy(value.key)}
                    >
                        <Copy className="size-4" /> Copy
                    </Button>
                </div>
                <p className="text-muted-foreground text-xs">
                    On the warehouse computer, put it in the service's settings
                    file with the ERP address {erpUrl}, or set it as
                    PACKING_AGENT_KEY. See docs/packing-verification for the
                    install steps.
                </p>
            </CardContent>
        </Card>
    );
}

function CameraLine({
    camera: c,
    onEdit,
    onPreview,
}: {
    camera: CameraRow;
    onEdit: () => void;
    onPreview: () => void;
}) {
    const [testing, setTesting] = useState(false);

    const test = async () => {
        setTesting(true);
        const res = await postJson<{
            ok: boolean;
            command_id?: number;
            message?: string;
        }>(cameraTest(c.id).url, {});

        if (!res.ok || !res.data.command_id) {
            setTesting(false);
            toast.error(res.data.message ?? 'Could not start the test.');

            return;
        }

        const id = res.data.command_id;
        const started = Date.now();

        // The recording service picks the test up on its next heartbeat.
        const poll = async (): Promise<void> => {
            const r = await fetch(commandRoute(id).url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const body = (await r.json()) as {
                status: string;
                result: {
                    ok?: boolean;
                    error?: string;
                    resolution?: string;
                    codec?: string;
                    fps?: number;
                } | null;
            };

            if (body.status === 'done' || body.status === 'failed') {
                setTesting(false);

                if (body.result?.ok) {
                    toast.success(
                        `${c.name} answers: ${body.result.resolution ?? '?'} ${body.result.codec ?? ''} ${body.result.fps ? `${body.result.fps} fps` : ''}`,
                    );
                } else {
                    toast.error(
                        `${c.name} did not answer: ${body.result?.error ?? 'no reason given'}`,
                    );
                }

                router.reload({ only: ['stations'] });

                return;
            }

            if (Date.now() - started > 45_000) {
                setTesting(false);
                toast.error(
                    'The recording service did not run the test. Is it connected?',
                );

                return;
            }

            window.setTimeout(() => void poll(), 1500);
        };

        void poll();
    };

    return (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3">
            <div className="min-w-0 space-y-0.5">
                <div className="flex flex-wrap items-center gap-2 font-medium">
                    <Video className="text-muted-foreground size-4" />
                    {c.name}
                    <StatusBadge variant={healthVariant(c.health)}>
                        {c.health_label}
                    </StatusBadge>
                    <span className="text-muted-foreground text-xs">
                        {c.role === 'label' ? 'Label camera' : 'Over the table'}
                    </span>
                    {!c.is_active && <StatusBadge>Off</StatusBadge>}
                    {c.record_audio && (
                        <StatusBadge variant="warning">Sound on</StatusBadge>
                    )}
                </div>
                <p className="text-muted-foreground font-mono text-xs break-all">
                    {c.url ?? '—'}
                </p>
                <p className="text-muted-foreground text-xs">
                    {[c.model, c.resolution, c.codec, c.fps && `${c.fps} fps`]
                        .filter(Boolean)
                        .join(' · ') || 'Not tested yet'}
                    {c.last_error && (
                        <span className="text-red-600"> · {c.last_error}</span>
                    )}
                </p>
            </div>
            <div className="flex gap-2">
                <Button size="sm" variant="outline" onClick={onPreview}>
                    Live view
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    disabled={testing}
                    onClick={() => void test()}
                >
                    {testing ? 'Testing…' : 'Test'}
                </Button>
                <Button size="sm" variant="outline" onClick={onEdit}>
                    <Pencil className="size-4" /> Edit
                </Button>
            </div>
        </div>
    );
}

function PreviewDialog({
    camera,
    onClose,
}: {
    camera: CameraRow;
    onClose: () => void;
}) {
    const [src, setSrc] = useState<string | null>(null);
    const [at, setAt] = useState<string | null>(null);
    const last = useRef<string | null>(null);

    useEffect(() => {
        let alive = true;

        // Each ask keeps the camera's live view on for a few seconds; the
        // service sends a picture about once a second while it is wanted.
        const tick = async () => {
            try {
                const r = await fetch(cameraPreview(camera.id).url, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                });

                if (alive && r.status === 200) {
                    const blob = await r.blob();
                    const url = URL.createObjectURL(blob);

                    if (last.current) {
                        URL.revokeObjectURL(last.current);
                    }

                    last.current = url;
                    setSrc(url);
                    setAt(r.headers.get('X-Taken-At'));
                }
            } catch {
                // Try again on the next tick.
            }
        };

        void tick();
        const t = window.setInterval(() => void tick(), 1000);

        return () => {
            alive = false;
            window.clearInterval(t);

            if (last.current) {
                URL.revokeObjectURL(last.current);
            }
        };
    }, [camera.id]);

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>{camera.name}: live view</DialogTitle>
                </DialogHeader>
                <div className="bg-muted relative flex aspect-video items-center justify-center overflow-hidden rounded-md">
                    {src ? (
                        <img
                            src={src}
                            alt={`Live view of ${camera.name}`}
                            className="h-full w-full object-contain"
                        />
                    ) : (
                        <p className="text-muted-foreground text-sm">
                            Waiting for the recording service to send a picture…
                        </p>
                    )}
                    {src && camera.parcel_area && (
                        <div
                            className="pointer-events-none absolute border-2 border-dashed border-emerald-400"
                            style={{
                                left: `${camera.parcel_area.x * 100}%`,
                                top: `${camera.parcel_area.y * 100}%`,
                                width: `${camera.parcel_area.w * 100}%`,
                                height: `${camera.parcel_area.h * 100}%`,
                            }}
                        />
                    )}
                </div>
                {at && (
                    <p className="text-muted-foreground text-xs">
                        Picture taken {when(at)}
                    </p>
                )}
            </DialogContent>
        </Dialog>
    );
}

function Toggle({
    id,
    label,
    hint,
    checked,
    onChange,
}: {
    id: string;
    label: string;
    hint?: string;
    checked: boolean;
    onChange: (v: boolean) => void;
}) {
    return (
        <div className="flex items-start gap-2">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(v) => onChange(v === true)}
            />
            <div className="grid gap-0.5 leading-none">
                <Label htmlFor={id}>{label}</Label>
                {hint && (
                    <p className="text-muted-foreground text-xs">{hint}</p>
                )}
            </div>
        </div>
    );
}

function AgentDialog({
    agent,
    facilities,
    onClose,
}: {
    agent: Agent | null;
    facilities: Option[];
    onClose: () => void;
}) {
    const form = useForm({
        name: agent?.name ?? '',
        facility_id: agent?.facility_id ? String(agent.facility_id) : '',
        is_active: agent?.is_active ?? true,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            facility_id: d.facility_id ? Number(d.facility_id) : null,
        }));
        const opts = { preserveScroll: true, onSuccess: onClose };

        if (agent) {
            form.patch(agentUpdate(agent.id).url, opts);
        } else {
            form.post(agentStore().url, opts);
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            {agent
                                ? `Edit ${agent.name}`
                                : 'Add recording service'}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="agent-name">Name</Label>
                        <Input
                            id="agent-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            placeholder="Paper Market packing PC"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label>Site</Label>
                        <SearchableSelect
                            value={form.data.facility_id}
                            onValueChange={(v) =>
                                form.setData('facility_id', v)
                            }
                            options={facilities}
                            placeholder="Any site"
                            clearable
                        />
                    </div>
                    {agent && (
                        <Toggle
                            id="agent-active"
                            label="Switched on"
                            hint="Switching off refuses its key at once."
                            checked={form.data.is_active}
                            onChange={(v) => form.setData('is_active', v)}
                        />
                    )}
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {agent ? 'Save' : 'Add and show key'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function StationDialog({
    station,
    stores,
    agents,
    onClose,
}: {
    station: Station | null;
    stores: Option[];
    agents: Agent[];
    onClose: () => void;
}) {
    const form = useForm({
        code: station?.code ?? '',
        name: station?.name ?? '',
        warehouse_id: station
            ? String(station.warehouse_id)
            : (stores[0]?.value ?? ''),
        agent_id: station?.agent_id
            ? String(station.agent_id)
            : agents[0]
              ? String(agents[0].id)
              : '',
        is_active: station?.is_active ?? true,
        require_evidence: station?.require_evidence ?? false,
        block_when_camera_offline: station?.block_when_camera_offline ?? true,
        ai_enabled: station?.ai_enabled ?? false,
        weight_check: station?.weight_check ?? false,
        weight_tolerance_grams: String(station?.weight_tolerance_grams ?? 50),
        pre_roll_seconds: String(station?.pre_roll_seconds ?? 5),
        post_roll_seconds: String(station?.post_roll_seconds ?? 3),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            warehouse_id: Number(d.warehouse_id) || null,
            agent_id: d.agent_id ? Number(d.agent_id) : null,
            weight_tolerance_grams: Number(d.weight_tolerance_grams),
            pre_roll_seconds: Number(d.pre_roll_seconds),
            post_roll_seconds: Number(d.post_roll_seconds),
        }));
        const opts = { preserveScroll: true, onSuccess: onClose };

        if (station) {
            form.patch(stationUpdate(station.id).url, opts);
        } else {
            form.post(stationStore().url, opts);
        }
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            {station
                                ? `Edit ${station.name}`
                                : 'Add packing table'}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid grid-cols-3 gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="st-code">Code</Label>
                            <Input
                                id="st-code"
                                value={form.data.code}
                                onChange={(e) =>
                                    form.setData('code', e.target.value)
                                }
                                placeholder="PM-T1"
                            />
                            <InputError message={form.errors.code} />
                        </div>
                        <div className="col-span-2 grid gap-2">
                            <Label htmlFor="st-name">Name</Label>
                            <Input
                                id="st-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                placeholder="Table 1"
                            />
                            <InputError message={form.errors.name} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label>Store</Label>
                        <SearchableSelect
                            value={form.data.warehouse_id}
                            onValueChange={(v) =>
                                form.setData('warehouse_id', v)
                            }
                            options={stores}
                        />
                        <InputError message={form.errors.warehouse_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label>Recorded by</Label>
                        <SearchableSelect
                            value={form.data.agent_id}
                            onValueChange={(v) => form.setData('agent_id', v)}
                            options={agents.map((a) => ({
                                value: String(a.id),
                                label: a.name,
                            }))}
                            placeholder="No recording service"
                            clearable
                        />
                    </div>
                    <div className="grid grid-cols-3 gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="st-pre">Seconds before</Label>
                            <Input
                                id="st-pre"
                                type="number"
                                min={0}
                                max={30}
                                value={form.data.pre_roll_seconds}
                                onChange={(e) =>
                                    form.setData(
                                        'pre_roll_seconds',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="st-post">Seconds after</Label>
                            <Input
                                id="st-post"
                                type="number"
                                min={0}
                                max={30}
                                value={form.data.post_roll_seconds}
                                onChange={(e) =>
                                    form.setData(
                                        'post_roll_seconds',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="st-tol">Weight ± grams</Label>
                            <Input
                                id="st-tol"
                                type="number"
                                min={1}
                                value={form.data.weight_tolerance_grams}
                                onChange={(e) =>
                                    form.setData(
                                        'weight_tolerance_grams',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                    </div>
                    <div className="space-y-3">
                        <Toggle
                            id="st-active"
                            label="In use"
                            checked={form.data.is_active}
                            onChange={(v) => form.setData('is_active', v)}
                        />
                        <Toggle
                            id="st-require"
                            label="No dispatch without verified evidence"
                            hint="Parcels of this store cannot be handed to a courier until their packing is verified or a supervisor lets them go. Switch on after testing."
                            checked={form.data.require_evidence}
                            onChange={(v) =>
                                form.setData('require_evidence', v)
                            }
                        />
                        <Toggle
                            id="st-block"
                            label="Stop packing when a camera is down"
                            checked={form.data.block_when_camera_offline}
                            onChange={(v) =>
                                form.setData('block_when_camera_offline', v)
                            }
                        />
                        <Toggle
                            id="st-weight"
                            label="Weigh each parcel"
                            hint="Asks for the weight before sealing; outside the tolerance the parcel waits for a supervisor."
                            checked={form.data.weight_check}
                            onChange={(v) => form.setData('weight_check', v)}
                        />
                        <Toggle
                            id="st-ai"
                            label="Visual check by the camera (trial)"
                            hint="Never passes a parcel on its own; anything unsure goes to a supervisor."
                            checked={form.data.ai_enabled}
                            onChange={(v) => form.setData('ai_enabled', v)}
                        />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

const STREAM_PATHS = [
    { value: '/ch1/main', label: '/ch1/main — EZVIZ main stream' },
    { value: '/ch1/sub', label: '/ch1/sub — EZVIZ sub stream' },
    { value: '/h264_stream', label: '/h264_stream — older EZVIZ' },
    {
        value: '/Streaming/Channels/101',
        label: '/Streaming/Channels/101 — Hikvision style',
    },
];

function CameraDialog({
    station,
    camera,
    roles,
    protocols,
    onClose,
}: {
    station: Station;
    camera: CameraRow | null;
    roles: Option[];
    protocols: Option[];
    onClose: () => void;
}) {
    const area = camera?.parcel_area;
    const form = useForm({
        name: camera?.name ?? `${station.name} camera`,
        role: camera?.role ?? 'overview',
        model: camera?.model ?? '',
        protocol: camera?.protocol ?? 'rtsp',
        ip_address: camera?.ip_address ?? '',
        rtsp_port: String(camera?.rtsp_port ?? 554),
        onvif_port: camera?.onvif_port ? String(camera.onvif_port) : '',
        stream_path: camera?.stream_path ?? '/ch1/main',
        username: camera?.username ?? 'admin',
        password: '',
        serial_number: camera?.serial_number ?? '',
        channel_no: String(camera?.channel_no ?? 1),
        cloud_app_key: camera?.cloud_app_key ?? '',
        cloud_app_secret: '',
        record_audio: camera?.record_audio ?? false,
        use_area: area !== null && area !== undefined,
        area_x: String(area?.x ?? 0.15),
        area_y: String(area?.y ?? 0.15),
        area_w: String(area?.w ?? 0.7),
        area_h: String(area?.h ?? 0.7),
        is_active: camera?.is_active ?? true,
    });

    const cloud = form.data.protocol === 'ezviz_cloud';

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            name: d.name,
            role: d.role,
            model: d.model || null,
            protocol: d.protocol,
            ip_address: d.ip_address || null,
            rtsp_port: Number(d.rtsp_port),
            onvif_port: d.onvif_port ? Number(d.onvif_port) : null,
            stream_path: d.stream_path,
            username: d.username,
            password: d.password || null,
            serial_number: d.serial_number || null,
            channel_no: Number(d.channel_no),
            cloud_app_key: d.cloud_app_key || null,
            cloud_app_secret: d.cloud_app_secret || null,
            record_audio: d.record_audio,
            parcel_area: d.use_area
                ? {
                      x: Number(d.area_x),
                      y: Number(d.area_y),
                      w: Number(d.area_w),
                      h: Number(d.area_h),
                  }
                : null,
            is_active: d.is_active,
        }));
        const opts = { preserveScroll: true, onSuccess: onClose };

        if (camera) {
            form.patch(cameraUpdate(camera.id).url, opts);
        } else {
            form.post(cameraStore(station.id).url, opts);
        }
    };

    const field = (
        key: keyof typeof form.data,
        label: string,
        props: React.InputHTMLAttributes<HTMLInputElement> = {},
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={`cam-${key}`}>{label}</Label>
            <Input
                id={`cam-${key}`}
                value={String(form.data[key])}
                onChange={(e) => form.setData(key, e.target.value as never)}
                {...props}
            />
            <InputError
                message={form.errors[key as keyof typeof form.errors]}
            />
        </div>
    );

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            {camera
                                ? `Edit ${camera.name}`
                                : `Add camera to ${station.name}`}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {field('name', 'Name')}
                        {field('model', 'Model', {
                            placeholder: 'EZVIZ C6N / H8c / C3TN',
                        })}
                        <div className="grid gap-2">
                            <Label>Looks at</Label>
                            <SearchableSelect
                                value={form.data.role}
                                onValueChange={(v) => form.setData('role', v)}
                                options={roles}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>Connect by</Label>
                            <SearchableSelect
                                value={form.data.protocol}
                                onValueChange={(v) =>
                                    form.setData('protocol', v)
                                }
                                options={protocols}
                            />
                        </div>
                    </div>

                    {!cloud && (
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="sm:col-span-2">
                                {field(
                                    'ip_address',
                                    'Address on the warehouse network',
                                    {
                                        placeholder: '192.168.1.64',
                                    },
                                )}
                            </div>
                            {form.data.protocol === 'onvif'
                                ? field('onvif_port', 'ONVIF port', {
                                      type: 'number',
                                      placeholder: '80',
                                  })
                                : field('rtsp_port', 'RTSP port', {
                                      type: 'number',
                                  })}
                        </div>
                    )}

                    {form.data.protocol === 'rtsp' && (
                        <div className="grid gap-2">
                            <Label htmlFor="cam-stream_path">Stream path</Label>
                            <Input
                                id="cam-stream_path"
                                list="stream-paths"
                                value={form.data.stream_path}
                                onChange={(e) =>
                                    form.setData('stream_path', e.target.value)
                                }
                            />
                            <datalist id="stream-paths">
                                {STREAM_PATHS.map((p) => (
                                    <option key={p.value} value={p.value}>
                                        {p.label}
                                    </option>
                                ))}
                            </datalist>
                            <InputError message={form.errors.stream_path} />
                        </div>
                    )}

                    <div className="grid gap-3 sm:grid-cols-2">
                        {field('username', 'User name')}
                        {field(
                            'password',
                            camera?.has_password
                                ? 'Password (leave blank to keep)'
                                : 'Password / verification code',
                            {
                                type: 'password',
                                autoComplete: 'new-password',
                            },
                        )}
                    </div>

                    {cloud && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {field('serial_number', 'Device serial number')}
                            {field('channel_no', 'Channel', { type: 'number' })}
                            {field(
                                'cloud_app_key',
                                'EZVIZ Open Platform AppKey',
                            )}
                            {field(
                                'cloud_app_secret',
                                camera?.has_cloud_secret
                                    ? 'AppSecret (leave blank to keep)'
                                    : 'AppSecret',
                                {
                                    type: 'password',
                                    autoComplete: 'new-password',
                                },
                            )}
                        </div>
                    )}

                    <div className="space-y-3">
                        <Toggle
                            id="cam-area"
                            label="Mark the parcel area (for the visual check)"
                            hint="As fractions of the picture: 0 is the left/top edge, 1 the right/bottom."
                            checked={form.data.use_area}
                            onChange={(v) => form.setData('use_area', v)}
                        />
                        {form.data.use_area && (
                            <div className="grid grid-cols-4 gap-3">
                                {field('area_x', 'Left', {
                                    type: 'number',
                                    step: '0.01',
                                })}
                                {field('area_y', 'Top', {
                                    type: 'number',
                                    step: '0.01',
                                })}
                                {field('area_w', 'Width', {
                                    type: 'number',
                                    step: '0.01',
                                })}
                                {field('area_h', 'Height', {
                                    type: 'number',
                                    step: '0.01',
                                })}
                            </div>
                        )}
                        <Toggle
                            id="cam-audio"
                            label="Record sound"
                            hint="Off by default. Switch on only if workers have been told."
                            checked={form.data.record_audio}
                            onChange={(v) => form.setData('record_audio', v)}
                        />
                        <Toggle
                            id="cam-active"
                            label="In use"
                            checked={form.data.is_active}
                            onChange={(v) => form.setData('is_active', v)}
                        />
                    </div>
                    <p className="text-muted-foreground text-xs">
                        The password is stored encrypted and is only given to
                        this table's recording service. Never open the camera's
                        port to the internet.
                    </p>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Retention({ days, choices }: { days: number; choices: number[] }) {
    const form = useForm({ retention_days: String(days) });

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Keep evidence for</CardTitle>
            </CardHeader>
            <CardContent>
                <form
                    className="flex flex-wrap items-end gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((d) => ({
                            retention_days: Number(d.retention_days),
                        }));
                        form.put(retentionRoute().url, {
                            preserveScroll: true,
                        });
                    }}
                >
                    <div className="w-48">
                        <SearchableSelect
                            value={form.data.retention_days}
                            onValueChange={(v) =>
                                form.setData('retention_days', v)
                            }
                            options={choices.map((c) => ({
                                value: String(c),
                                label: `${c} days`,
                            }))}
                        />
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        Save
                    </Button>
                    <p className="text-muted-foreground text-xs">
                        Parcels under complaint are kept until the complaint is
                        settled, then for this long again.
                    </p>
                </form>
            </CardContent>
        </Card>
    );
}

function Weights({
    rows,
}: {
    rows: { id: number; code: string; name: string; grams: number | null }[];
}) {
    const [filter, setFilter] = useState('');
    const form = useForm({
        weights: rows.map((r) => ({
            id: r.id,
            grams: r.grams === null ? '' : String(r.grams),
        })),
    });

    const shown = rows.filter((r) =>
        `${r.code} ${r.name}`.toLowerCase().includes(filter.toLowerCase()),
    );

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 space-y-0">
                <CardTitle className="text-base">
                    Product weights (for weighing parcels)
                </CardTitle>
                <Input
                    className="w-56"
                    placeholder="Find a product"
                    value={filter}
                    onChange={(e) => setFilter(e.target.value)}
                />
            </CardHeader>
            <CardContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((d) => ({
                            weights: d.weights.map((w) => ({
                                id: w.id,
                                grams: w.grams === '' ? null : Number(w.grams),
                            })),
                        }));
                        form.put(weightsRoute().url, { preserveScroll: true });
                    }}
                    className="space-y-3"
                >
                    <div className="max-h-80 overflow-y-auto rounded-md border">
                        <table className="w-full text-sm">
                            <tbody>
                                {shown.map((r) => {
                                    const i = form.data.weights.findIndex(
                                        (w) => w.id === r.id,
                                    );

                                    return (
                                        <tr key={r.id} className="border-b">
                                            <td className="px-3 py-1.5">
                                                <span className="text-muted-foreground mr-2 font-mono text-xs">
                                                    {r.code}
                                                </span>
                                                {r.name}
                                            </td>
                                            <td className="w-36 px-3 py-1.5">
                                                <Input
                                                    type="number"
                                                    min={1}
                                                    placeholder="grams"
                                                    value={
                                                        form.data.weights[i]
                                                            ?.grams ?? ''
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'weights',
                                                            form.data.weights.map(
                                                                (w, j) =>
                                                                    j === i
                                                                        ? {
                                                                              ...w,
                                                                              grams: e
                                                                                  .target
                                                                                  .value,
                                                                          }
                                                                        : w,
                                                            ),
                                                        )
                                                    }
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        Save weights
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}
