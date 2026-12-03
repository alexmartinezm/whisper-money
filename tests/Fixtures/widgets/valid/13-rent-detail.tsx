import {
    Amount,
    Button,
    ChartTooltip,
    formatMoney,
    Input,
    Label,
    Select,
    SelectItem,
    Switch,
    Tabs,
    TabsContent,
    useWidgetData,
    useWidgetEnv,
    wm,
} from '@whisper-money/widget-sdk';
import { Download, Info } from 'lucide-react';
import { useState } from 'react';
import { Bar, BarChart, ResponsiveContainer, XAxis } from 'recharts';

export default function Rent() {
    const { buckets } = useWidgetData().rent.data;
    const { privacyMode } = useWidgetEnv();
    const [open, setOpen] = useState(false);
    const [tab, setTab] = useState('history');
    const [expected, setExpected] = useState('1200');
    const [committed, setCommitted] = useState('1200');
    const [isExpected, setIsExpected] = useState(true);
    const [day, setDay] = useState('1');
    const [picked, setPicked] = useState<string | null>(null);
    const last = buckets.at(-1);

    return (
        <div className="flex h-full flex-col gap-2 p-4">
            <div className="flex items-center justify-between gap-2">
                <h3 className="text-sm font-medium text-muted-foreground">
                    Alquiler
                </h3>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label="Descargar CSV"
                    onClick={() => wm.download('alquiler', buckets)}
                >
                    <Download size={16} />
                </Button>
            </div>
            <p className="flex items-center gap-1 text-xs text-muted-foreground">
                <Info size={12} />
                Cobros con la etiqueta Alquiler.
            </p>
            {last ? (
                <Amount
                    amount={last.sum}
                    currency={last.currency}
                    className="text-2xl font-semibold"
                />
            ) : null}
            <p className="text-xs text-muted-foreground">
                {isExpected ? 'Esperado' : 'No esperado'} · {committed} € el día{' '}
                {day}
            </p>
            <Button variant="outline" size="sm" onClick={() => setOpen(!open)}>
                {open ? 'Ver menos' : 'Ver más'}
            </Button>
            {open ? (
                <Tabs
                    tabs={[
                        { value: 'history', label: 'Historial' },
                        { value: 'settings', label: 'Ajustes' },
                    ]}
                    value={tab}
                    onValueChange={setTab}
                >
                    <TabsContent
                        value="history"
                        className="flex flex-col gap-4"
                    >
                        <ul className="flex flex-col divide-y">
                            {buckets.map((bucket) => (
                                <li
                                    key={bucket.month}
                                    className="flex items-center justify-between gap-2 py-1"
                                >
                                    <span className="text-sm">
                                        {bucket.month}
                                        {picked === bucket.month
                                            ? ' · revisado'
                                            : ''}
                                    </span>
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setPicked(bucket.month)}
                                    >
                                        Marcar como revisado
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        <div className="h-64">
                            <ResponsiveContainer width="100%" height="100%">
                                <BarChart data={buckets}>
                                    <XAxis
                                        dataKey="month"
                                        tickLine={false}
                                        axisLine={false}
                                    />
                                    <Bar
                                        dataKey="sum"
                                        fill="var(--color-chart-1)"
                                        radius={4}
                                    />
                                    <ChartTooltip
                                        valueFormatter={(value) =>
                                            privacyMode
                                                ? '•••'
                                                : formatMoney(value, 'EUR')
                                        }
                                    />
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </TabsContent>
                    <TabsContent
                        value="settings"
                        className="flex flex-col gap-4 @xl:grid @xl:grid-cols-2"
                    >
                        <Label className="flex flex-col gap-2">
                            Alquiler mensual esperado
                            <Input
                                type="number"
                                min={0}
                                value={expected}
                                onValueChange={setExpected}
                                onCommit={(value) => setCommitted(value)}
                            />
                        </Label>
                        <Label className="flex flex-col gap-2">
                            Día de cobro
                            <Select value={day} onValueChange={setDay}>
                                <SelectItem value="1">Día 1</SelectItem>
                                <SelectItem value="5">Día 5</SelectItem>
                            </Select>
                        </Label>
                        <Label className="flex items-center justify-between gap-2">
                            Este mes se espera cobro
                            <Switch
                                checked={isExpected}
                                onCheckedChange={setIsExpected}
                            />
                        </Label>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() =>
                                wm.open({
                                    transactions: { search: 'Alquiler' },
                                })
                            }
                        >
                            Ver movimientos
                        </Button>
                    </TabsContent>
                </Tabs>
            ) : null}
        </div>
    );
}
