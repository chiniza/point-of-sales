import DashboardLayout from '@/Themes/Modern/Layouts/DashboardLayout';
import { Head, router } from '@inertiajs/react';
import { Field, Input } from '@/Themes/Modern/Components/UI/Field';
import DateInput from '@/Themes/Modern/Components/UI/DateInput';
import Select from '@/Themes/Modern/Components/UI/Select';
import Table from '@/Themes/Modern/Components/UI/Table';
import Card from '@/Themes/Modern/Components/UI/Card';
import PageHeader from '@/Themes/Modern/Components/UI/PageHeader';
import Pagination from '@/Themes/Modern/Components/UI/Pagination';
import Badge from '@/Themes/Modern/Components/UI/Badge';
import { formatDateTime } from '@/Utils/format';
import { IconHistory } from '@tabler/icons-react';
import { useTranslation } from 'react-i18next';

export default function Index({ stockMutations, products, warehouses = [], filters, existencias, search = "" }) {
    const { t } = useTranslation();
    const updateFilter = (key, value) => {
        router.get(
            route('stock-mutations.index'),
            { ...filters, [key]: value },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={t('stockMutations.pageTitle')} />

            <PageHeader className="mb-6" title={t('stockMutations.pageTitle')} description={t('stockMutations.subtitle')} />

            <Card bodyClassName="p-4" className="mb-4">
                <div className="grid grid-cols-1 items-end gap-3 md:grid-cols-5">
                    <Field label={t('products.title')}>
                        <Select value={filters.product_id || ''} onChange={(event) => updateFilter('product_id', event.target.value)}>
                            <option value="">{t('stockMutations.allProducts')}</option>
                            {products.map((product) => (
                                <option key={product.id} value={product.id}>
                                    {product.title}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    <Field label={t('common.labels.type')}>
                        <Select value={filters.mutation_type || ''} onChange={(event) => updateFilter('mutation_type', event.target.value)}>
                            <option value="">{t('common.labels.allTypes')}</option>
                            <option value="in">{t('stockMutations.typeIn')}</option>
                            <option value="out">{t('stockMutations.typeOut')}</option>
                            <option value="adjustment">{t('stockMutations.typeAdjustment')}</option>
                        </Select>
                    </Field>

                    <Field label={t('stockOpnames.warehouse')}>
                        <Select value={filters.warehouse_id || ''} onChange={(event) => updateFilter('warehouse_id', event.target.value)}>
                            <option value="">{t('stockOpnames.allWarehouses')}</option>
                            {warehouses.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.code} — {w.name}
                                </option>
                            ))}
                        </Select>
                    </Field>

                    <Field label={t('stockOpnames.fromDate')}>
                        <DateInput value={filters.date_from || ''} onChange={(event) => updateFilter('date_from', event.target.value)} />
                    </Field>

                    <Field label={t('stockOpnames.toDate')}>
                        <DateInput value={filters.date_to || ''} onChange={(event) => updateFilter('date_to', event.target.value)} />
                    </Field>
                </div>
            </Card>

            <div className="mb-4 overflow-x-auto rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"><h2 className="mb-2 font-semibold">Existencias por almacén</h2><p className="mb-3 text-sm opacity-70">Total = suma derivada de almacenes visibles. Busca sin acentos, marca, EAN pieza/caja o SKU.</p><Input aria-label="Buscar existencias" defaultValue={search} placeholder="collarin, Megalabs, EAN caja…" className="mb-3 h-11 w-full rounded border px-3" onKeyDown={(e)=>{if(e.key==="Enter")router.get(route("stock-mutations.index"),{...filters,search:e.currentTarget.value},{preserveState:true,replace:true});}}/><Table className="min-w-full text-sm"><Table.Thead><Table.Tr><Table.Th className="text-left">Producto</Table.Th>{warehouses.map(w=><Table.Th key={w.id}>{w.code} — {w.name}</Table.Th>)}<Table.Th>Total derivado</Table.Th></Table.Tr></Table.Thead><Table.Tbody>{(existencias?.data??[]).map(p=><Table.Tr key={p.id}><Table.Td>{p.title}<div className="text-xs opacity-60">{p.brand} · {p.sku} · {p.barcode}</div></Table.Td>{warehouses.map(w=><Table.Td key={w.id} className="text-center">{p.by_warehouse?.[w.id]??0}</Table.Td>)}<Table.Td className="text-center font-semibold">{p.total}</Table.Td></Table.Tr>)}</Table.Tbody></Table>{!(existencias?.data?.length)&&<p className="py-4 text-sm">Sin resultados para esa búsqueda.</p>}</div>
<Card title={t('stockMutations.historyTitle')} bodyClassName="!p-0">
                <Table>
                    <Table.Thead>
                        <Table.Tr>
                            <Table.Th>{t('products.title')}</Table.Th>
                            <Table.Th>{t('common.labels.type')}</Table.Th>
                            <Table.Th>{t('common.labels.quantity')}</Table.Th>
                            <Table.Th>{t('stockMutations.beforeAfter')}</Table.Th>
                            <Table.Th>{t('stockOpnames.warehouse')}</Table.Th>
                            <Table.Th>{t('stockMutations.reference')}</Table.Th>
                            <Table.Th>{t('stockOpnames.createdBy')}</Table.Th>
                            <Table.Th>{t('stockMutations.time')}</Table.Th>
                        </Table.Tr>
                    </Table.Thead>
                    <Table.Tbody>
                        {stockMutations.data.length > 0 ? (
                            stockMutations.data.map((mutation) => (
                                <Table.Tr key={mutation.id}>
                                    <Table.Td>
                                        <div>
                                            <p className="font-medium text-[var(--m-text)]">{mutation.product?.title || '-'}</p>
                                            <p className="text-xs text-[var(--m-muted)]">
                                                {mutation.product?.barcode || mutation.product?.sku || '-'}
                                            </p>
                                        </div>
                                    </Table.Td>
                                    <Table.Td>
                                        <Badge tone="neutral">{mutation.mutation_type}</Badge>
                                    </Table.Td>
                                    <Table.Td>{mutation.qty}</Table.Td>
                                    <Table.Td>
                                        {mutation.stock_before} → {mutation.stock_after}
                                    </Table.Td>
                                    <Table.Td>{mutation.warehouse?.name || '-'}</Table.Td>
                                    <Table.Td>
                                        <div>
                                            <p className="text-sm font-medium text-[var(--m-text)]">{mutation.reference_type}</p>
                                            <p className="text-xs text-[var(--m-muted)]">{mutation.notes || '-'}</p>
                                        </div>
                                    </Table.Td>
                                    <Table.Td>{mutation.creator?.name || '-'}</Table.Td>
                                    <Table.Td>
                                        {formatDateTime(mutation.created_at, { dateStyle: 'medium', timeStyle: 'short' })}
                                    </Table.Td>
                                </Table.Tr>
                            ))
                        ) : (
                            <Table.Td colSpan={8}>
                                <div className="flex min-h-40 items-center justify-center px-6 py-10 text-center">
                                    <div>
                                        <div className="mx-auto mb-3 flex h-16 w-16 items-center justify-center rounded-full bg-[var(--m-surface-muted)]">
                                            <IconHistory size={28} aria-hidden="true" className="text-[var(--m-faint)]" />
                                        </div>
                                        <p className="text-sm text-[var(--m-muted)]">{t('stockMutations.empty')}</p>
                                    </div>
                                </div>
                            </Table.Td>
                        )}
                    </Table.Tbody>
                </Table>
            </Card>

            {stockMutations.last_page > 1 && (
                <div className="mt-4">
                    <Pagination links={stockMutations.links} perPage={stockMutations.per_page} />
                </div>
            )}
        </>
    );
}

Index.layout = (page) => <DashboardLayout children={page} />;