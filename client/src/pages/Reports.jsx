import { Fragment, useCallback, useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowDownToLine,
  ArrowLeftRight,
  ArrowUpFromLine,
  Boxes,
  ChevronDown,
  ChevronRight,
  ClipboardList,
  Download,
  FileBarChart2,
  FileSpreadsheet,
  FilterX,
  PackageCheck,
  PackageX,
  Printer,
  Search,
} from 'lucide-react';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { EmptyState, LoadingState, SectionCard, StatusBadge } from '../components/common';
import { BorrowStatusBadge, TransactionTypeBadge } from '../components/badges';
import { REPORT_TYPES } from '../utils/constants';
import { exportCSV, exportPDF, formatDate, formatDateTime, formatNumber, todayISO } from '../utils/format';
import { useDataSync } from '../utils/dataSync';
import { can } from '../utils/permissions';

const TYPE_ICONS = {
  inventory: Boxes,
  available: PackageCheck,
  low: AlertTriangle,
  out: PackageX,
  'stock-in': ArrowDownToLine,
  'stock-out': ArrowUpFromLine,
  borrows: ClipboardList,
  transactions: ArrowLeftRight,
};

const SUMMARY_LABELS = {
  totalItems: 'Total items',
  totalQuantity: 'Total quantity',
  lowStock: 'Low stock',
  outOfStock: 'Out of stock',
  totalTransactions: 'Transactions',
  stockIn: 'Stock in',
  stockOut: 'Stock out',
  totalRecords: 'Records',
  active: 'Active',
  overdue: 'Overdue',
  returned: 'Returned',
};

const DATE_KEYS = new Set(['date', 'dateAdded', 'lastUpdated', 'dateBorrowed', 'expectedReturnDate', 'actualReturnDate']);
const NUMERIC_KEYS = new Set(['quantity', 'balanceAfter', 'minimumStock']);
const INVENTORY_GROUP_KEYS = ['name', 'categoryId', 'description', 'unit', 'minimumStock', 'location', 'isBorrowable'];
const INVENTORY_VARIANT_COLUMN_KEYS = new Set(['itemCode', 'condition', 'quantity', 'minimumStock', 'status', 'dateAdded']);

function sortReportRows(rows, sortKey, direction) {
  if (!sortKey) return rows;

  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  const getValue = (row) => {
    const value = row[sortKey];
    if (sortKey === 'recordedBy') return value?.name;
    if (sortKey === 'condition' && Array.isArray(row.conditions)) return row.conditions.join(', ');
    if (sortKey === 'itemCode' && row.sortItemCode) return row.sortItemCode;
    return value;
  };

  return [...rows].sort((firstRow, secondRow) => {
    const firstValue = getValue(firstRow);
    const secondValue = getValue(secondRow);
    const firstEmpty = firstValue === null || firstValue === undefined || firstValue === '';
    const secondEmpty = secondValue === null || secondValue === undefined || secondValue === '';

    if (firstEmpty || secondEmpty) {
      return firstEmpty === secondEmpty ? 0 : firstEmpty ? 1 : -1;
    }

    let comparison;
    if (NUMERIC_KEYS.has(sortKey)) {
      comparison = Number(firstValue) - Number(secondValue);
    } else if (DATE_KEYS.has(sortKey)) {
      const firstDate = Date.parse(firstValue);
      const secondDate = Date.parse(secondValue);
      comparison = Number.isNaN(firstDate) || Number.isNaN(secondDate)
        ? collator.compare(String(firstValue), String(secondValue))
        : firstDate - secondDate;
    } else {
      comparison = collator.compare(String(firstValue), String(secondValue));
    }

    return direction === 'asc' ? comparison : -comparison;
  });
}

function groupInventoryRows(rows) {
  const groups = new Map();
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

  rows.forEach((row) => {
    const key = JSON.stringify(INVENTORY_GROUP_KEYS.map((column) => row[column]));
    let group = groups.get(key);
    if (!group) {
      group = {
        ...row,
        key,
        quantity: 0,
        variants: [],
        conditions: [],
        sortItemCode: row.itemCode,
      };
      groups.set(key, group);
    }

    group.quantity += Number(row.quantity) || 0;
    group.variants.push(row);
    if (collator.compare(row.itemCode, group.sortItemCode) < 0) group.sortItemCode = row.itemCode;
    if (!group.conditions.includes(row.condition)) group.conditions.push(row.condition);
    if (row.dateAdded && (!group.dateAdded || row.dateAdded < group.dateAdded)) group.dateAdded = row.dateAdded;
  });

  return [...groups.values()].map((group) => {
    const variants = [...group.variants].sort((first, second) =>
      collator.compare(first.condition, second.condition) || collator.compare(first.itemCode, second.itemCode)
    );
    const conditions = [...group.conditions].sort(collator.compare);
    const status = group.quantity === 0
      ? 'Out of Stock'
      : group.quantity <= Number(group.minimumStock) ? 'Low Stock' : 'In Stock';

    return { ...group, variants, conditions, condition: conditions.join(', '), status };
  });
}

function renderCell(row, column) {
  const value = row[column.key];
  if (column.key === 'status') return <StatusBadge status={value} />;
  if (column.key === 'displayStatus') return <BorrowStatusBadge status={value} />;
  if (column.key === 'type') return <TransactionTypeBadge type={value} />;
  if (column.key === 'recordedBy') return value?.name || '—';
  if (column.key === 'quantity' || column.key === 'balanceAfter' || column.key === 'minimumStock') return formatNumber(value);
  if (DATE_KEYS.has(column.key)) return formatDate(value);
  if (value === null || value === undefined || value === '') return '—';
  return String(value);
}

export default function Reports() {
  const { user } = useAuth();
  const canReadTransactions = can(user?.role, 'transactions:read');
  const canReadBorrows = can(user?.role, 'borrows:read');
  const canGenerateReports = can(user?.role, 'reports:generate');
  const availableReportTypes = useMemo(
    () =>
      REPORT_TYPES.filter(({ value }) => {
        if (value === 'borrows') {
          return canReadBorrows;
        }
        if (['stock-in', 'stock-out', 'transactions'].includes(value)) {
          return canReadTransactions;
        }
        return true;
      }),
    [canReadBorrows, canReadTransactions]
  );
  const toast = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const [type, setType] = useState(() => {
    const requestedType = searchParams.get('type') || 'inventory';
    return availableReportTypes.some((entry) => entry.value === requestedType) ? requestedType : 'inventory';
  });
  const [filters, setFilters] = useState({ from: '', to: '', category: '', search: '' });
  const [sortBy, setSortBy] = useState('');
  const [sortDirection, setSortDirection] = useState('asc');
  const [expandedGroups, setExpandedGroups] = useState({});
  const [categories, setCategories] = useState([]);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [reloadKey, setReloadKey] = useState(0);

  useEffect(() => {
    setSortBy('');
    setSortDirection('asc');
  }, [type]);

  useEffect(() => {
    api
      .get('/categories')
      .then((result) => setCategories(result.categories))
      .catch(() => setCategories([]));
  }, [reloadKey]);

  // /reports?type=low deep links from the dashboard.
  useEffect(() => {
    const wanted = searchParams.get('type');
    if (wanted) {
      setType(availableReportTypes.some((entry) => entry.value === wanted) ? wanted : 'inventory');
      setSearchParams({}, { replace: true });
    }
  }, [availableReportTypes, searchParams, setSearchParams]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const result = await api.get('/reports', { type, ...filters });
      setData(result);
    } catch {
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [type, filters]);

  useEffect(() => {
    const timer = setTimeout(load, 200);
    return () => clearTimeout(timer);
  }, [load, reloadKey]);

  useDataSync(() => setReloadKey((key) => key + 1));

  const activeType = availableReportTypes.find((entry) => entry.value === type);
  const rows = data?.rows || [];
  const columns = data?.columns || [];
  const summary = data?.summary || {};
  const isInventoryReport = ['inventory', 'available', 'low', 'out'].includes(type);
  const activeSortKey = columns.some((column) => column.key === sortBy) ? sortBy : '';
  const groupedRows = useMemo(() => (isInventoryReport ? groupInventoryRows(rows) : []), [isInventoryReport, rows]);
  const sortedRows = useMemo(() => sortReportRows(rows, activeSortKey, sortDirection), [activeSortKey, rows, sortDirection]);
  const sortedGroupedRows = useMemo(
    () => sortReportRows(groupedRows, activeSortKey, sortDirection),
    [activeSortKey, groupedRows, sortDirection]
  );
  const displayRows = isInventoryReport ? sortedGroupedRows : sortedRows;
  const variantColumns = columns.filter((column) => INVENTORY_VARIANT_COLUMN_KEYS.has(column.key));

  const summaryItems = useMemo(
    () =>
      Object.entries(summary)
        .filter(([, value]) => typeof value === 'number')
        .map(([key, value]) => ({ label: SUMMARY_LABELS[key] || key, value: formatNumber(value) })),
    [summary]
  );

  const subtitle = useMemo(() => {
    const parts = [];
    if (filters.from || filters.to) {
      parts.push(
        `Period: ${filters.from ? formatDate(filters.from) : 'start'} – ${filters.to ? formatDate(filters.to) : 'today'}`
      );
    } else parts.push('All dates');
    if (filters.category) parts.push(`Category: ${filters.category}`);
    if (filters.search) parts.push(`Search: "${filters.search}"`);
    return parts.join(' · ');
  }, [filters]);

  const fileBase = `inventory-${type}-${todayISO()}`;

  const handleExportCSV = () => {
    if (!rows.length) {
      toast.error('There are no records to export.');
      return;
    }
    exportCSV(`${fileBase}.csv`, columns, sortedRows);
    toast.success('CSV report downloaded.');
  };

  const handleExportPDF = async () => {
    if (!rows.length) {
      toast.error('There are no records to export.');
      return;
    }
    try {
      await exportPDF({
        filename: `${fileBase}.pdf`,
        title: activeType?.label || 'Inventory report',
        subtitle: `${subtitle} · Generated ${formatDateTime(new Date())} by ${user?.name}`,
        columns,
        rows: sortedRows,
        summary: summaryItems,
      });
      toast.success('PDF report downloaded.');
    } catch {
      toast.error('Unable to generate the PDF. Please try again.');
    }
  };

  const handlePrint = () => {
    if (!rows.length) {
      toast.error('There are no records to print.');
      return;
    }
    window.print();
  };

  const hasFilters = Boolean(filters.search || filters.from || filters.to || filters.category);

  return (
    <div className="reports-page">
      <div className="reports-controls no-print">
        <div className="page-head" style={{ marginBottom: 12 }}>
          <div>
            <h1>Reports</h1>
            <p>
              {canGenerateReports
                ? 'Generate inventory and transaction reports, then print or export them for filing and review.'
                : 'View inventory information and reports.'}
            </p>
          </div>
          {canGenerateReports && (
            <div className="page-head-actions">
              <button type="button" className="btn btn-secondary" onClick={handleExportCSV}>
                <FileSpreadsheet size={15} /> Export CSV
              </button>
              <button type="button" className="btn btn-secondary" onClick={handleExportPDF}>
                <Download size={15} /> Export PDF
              </button>
              <button type="button" className="btn btn-primary" onClick={handlePrint}>
                <Printer size={15} /> Print
              </button>
            </div>
          )}
        </div>

        <SectionCard
          title="Report type"
          description={canGenerateReports ? 'Choose the report you want to generate' : 'Choose an inventory report to view'}
          icon={FileBarChart2}
        >
          <div className="report-types">
            {availableReportTypes.map((entry) => {
              const Icon = TYPE_ICONS[entry.value] || FileBarChart2;
              return (
                <button
                  type="button"
                  key={entry.value}
                  className={`report-type ${type === entry.value ? 'active' : ''}`}
                  aria-pressed={type === entry.value}
                  onClick={() => setType(entry.value)}
                >
                  <span className="rt-icon">
                    <Icon size={15} />
                  </span>
                  <span>
                    <b>{entry.label}</b>
                    <small>{entry.description}</small>
                  </span>
                </button>
              );
            })}
          </div>
        </SectionCard>

        <div className="card" style={{ marginTop: 12 }}>
          <div className="filters" style={{ borderBottom: 'none', padding: 0 }}>
            <div className="input-icon-wrap search">
              <Search size={15} />
              <input
                className="input"
                placeholder="Search item, borrower, reference…"
                value={filters.search}
                onChange={(event) => setFilters({ ...filters, search: event.target.value })}
                aria-label="Search report"
              />
            </div>
            <input
              type="date"
              className="input"
              style={{ width: 'auto' }}
              value={filters.from}
              onChange={(event) => setFilters({ ...filters, from: event.target.value })}
              aria-label="Report from date"
            />
            <input
              type="date"
              className="input"
              style={{ width: 'auto' }}
              value={filters.to}
              onChange={(event) => setFilters({ ...filters, to: event.target.value })}
              aria-label="Report to date"
            />
            <select
              className="select"
              value={filters.category}
              onChange={(event) => setFilters({ ...filters, category: event.target.value })}
              aria-label="Filter by category"
            >
              <option value="">All categories</option>
              {categories.map((category) => (
                <option key={category.id} value={category.name}>
                  {category.name}
                </option>
              ))}
            </select>
            <select
              className="select report-sort-select"
              value={sortBy}
              onChange={(event) => setSortBy(event.target.value)}
              aria-label="Sort report by"
            >
              <option value="">Default order</option>
              {columns.map((column) => (
                <option key={column.key} value={column.key}>{column.label}</option>
              ))}
            </select>
            <select
              className="select report-sort-direction"
              value={sortDirection}
              onChange={(event) => setSortDirection(event.target.value)}
              aria-label="Sort direction"
              disabled={!activeSortKey}
            >
              <option value="asc">Ascending</option>
              <option value="desc">Descending</option>
            </select>
            {hasFilters && (
              <button
                type="button"
                className="btn btn-ghost btn-sm"
                onClick={() => setFilters({ from: '', to: '', category: '', search: '' })}
              >
                <FilterX size={14} /> Clear
              </button>
            )}
            <div className="spacer" />
            <span className="filter-count">
              {loading ? 'Generating…' : isInventoryReport ? `${groupedRows.length} item group(s)` : `${rows.length} record(s)`}
            </span>
          </div>
        </div>
      </div>

      <div className="reports-results">
        <SectionCard className="flush print-area">
          <div className="report-title">
            <div className="row" style={{ justifyContent: 'space-between', gap: 10 }}>
              <div>
                <h2>{activeType?.label}</h2>
                <p>{subtitle}</p>
              </div>
              <span className="badge badge-neutral no-dot">Generated {formatDate(new Date())}</span>
            </div>
          </div>

          {summaryItems.length > 0 && (
            <div className="report-summary">
              {summaryItems.map((item) => (
                <div className="rs" key={item.label}>
                  <b>{item.value}</b>
                  <span>{item.label}</span>
                </div>
              ))}
            </div>
          )}

          {loading ? (
            <LoadingState label="Generating report…" rows={7} columns={6} />
          ) : !rows.length ? (
            <EmptyState
              icon={FileBarChart2}
              title="No records for this report"
              description="Try adjusting the date range, category or search filters. Reports reflect the records currently stored in the inventory database."
            />
          ) : (
            <>
              <div className={`table-wrap ${isInventoryReport ? 'report-screen-table' : ''}`}>
                <table className={`data report-table ${isInventoryReport ? 'inventory-report-table' : ''}`}>
                  {isInventoryReport && (
                    <colgroup>
                      <col className="report-col-id" />
                      <col className="report-col-name" />
                      <col className="report-col-category" />
                      <col className="report-col-quantity" />
                      <col className="report-col-unit" />
                      <col className="report-col-minimum" />
                      <col className="report-col-status" />
                      <col className="report-col-location" />
                      <col className="report-col-condition" />
                      <col className="report-col-date" />
                    </colgroup>
                  )}
                  <thead>
                    <tr>
                      {columns.map((column) => (
                        <th key={column.key} className={column.align === 'right' ? 'num' : ''}>
                          {column.label}
                        </th>
                      ))}
                    </tr>
                  </thead>
                  <tbody>
                    {displayRows.map((row, index) => {
                      if (!isInventoryReport) {
                        return (
                          <tr key={row.id || `${row.reference || index}`}>
                            {columns.map((column) => (
                              <td key={column.key} className={column.align === 'right' ? 'num' : ''}>
                                {renderCell(row, column)}
                              </td>
                            ))}
                          </tr>
                        );
                      }

                      const hasVariants = row.variants.length > 1;
                      const expanded = Boolean(expandedGroups[row.key]);

                      return (
                        <Fragment key={row.key}>
                          <tr className={row.status !== 'In Stock' ? 'is-low' : ''}>
                            {columns.map((column) => (
                              <td key={column.key} className={column.align === 'right' ? 'num' : ''}>
                                {hasVariants && column.key === 'itemCode' ? (
                                  <button
                                    type="button"
                                    className="report-variant-toggle"
                                    aria-label={`${expanded ? 'Collapse' : 'Expand'} ${row.name} condition variants`}
                                    aria-expanded={expanded}
                                    onClick={() => setExpandedGroups((current) => ({ ...current, [row.key]: !current[row.key] }))}
                                  >
                                    {expanded ? <ChevronDown size={14} /> : <ChevronRight size={14} />}
                                    <span>{row.variants.length} variants</span>
                                  </button>
                                ) : hasVariants && column.key === 'condition' ? (
                                  <span>{row.conditions.length} conditions</span>
                                ) : (
                                  renderCell(row, column)
                                )}
                              </td>
                            ))}
                          </tr>
                          {hasVariants && expanded && (
                            <tr className="inventory-variants-row">
                              <td colSpan={columns.length}>
                                <div className="inventory-variants-panel">
                                  <table className="data inventory-variants-table report-variants-table">
                                    <thead>
                                      <tr>
                                        {variantColumns.map((column) => (
                                          <th key={column.key} className={column.align === 'right' ? 'num' : ''}>
                                            {column.label}
                                          </th>
                                        ))}
                                      </tr>
                                    </thead>
                                    <tbody>
                                      {row.variants.map((variant) => (
                                        <tr key={variant.id} className={variant.status !== 'In Stock' ? 'is-low' : ''}>
                                          {variantColumns.map((column) => (
                                            <td key={column.key} className={column.align === 'right' ? 'num' : ''}>
                                              {renderCell(variant, column)}
                                            </td>
                                          ))}
                                        </tr>
                                      ))}
                                    </tbody>
                                  </table>
                                </div>
                              </td>
                            </tr>
                          )}
                        </Fragment>
                      );
                    })}
                  </tbody>
                </table>
              </div>
              {isInventoryReport && (
                <div className="table-wrap report-print-table">
                  <table className="data report-table">
                    <thead>
                      <tr>
                        {columns.map((column) => (
                          <th key={column.key} className={column.align === 'right' ? 'num' : ''}>
                            {column.label}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {sortedRows.map((row, index) => (
                        <tr key={row.id || `${row.reference || index}`}>
                          {columns.map((column) => (
                            <td key={column.key} className={column.align === 'right' ? 'num' : ''}>
                              {renderCell(row, column)}
                            </td>
                          ))}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </>
          )}

          <div className="report-meta">
            <span>
              Generated by <strong>{user?.name}</strong> ({user?.role}) on {formatDateTime(data?.generatedAt || new Date())}
            </span>
            <span>School Inventory Management System · Cavite State University</span>
          </div>
        </SectionCard>
      </div>
    </div>
  );
}
