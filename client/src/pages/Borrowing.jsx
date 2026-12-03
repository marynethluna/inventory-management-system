import { useCallback, useEffect, useMemo, useState } from 'react';
import { useLocation, useSearchParams } from 'react-router-dom';
import {
  CalendarClock,
  CheckCircle2,
  ClipboardList,
  Clock,
  FilterX,
  Plus,
  RotateCcw,
  Search,
  Undo2,
} from 'lucide-react';
import api from '../api/client';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { PageHeader, EmptyState, LoadingState, Pagination, SectionCard } from '../components/common';
import { BorrowStatusBadge } from '../components/badges';
import { Modal } from '../components/Modal';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { ItemSelect } from '../components/ItemSelect';
import { addDaysISO, formatDateTime, formatNumber, nowLocalISO, todayISO } from '../utils/format';
import { useDataSync } from '../utils/dataSync';
import { can } from '../utils/permissions';

const LIMIT = 12;

function BorrowModal({ open, onClose, items, onSaved }) {
  const initialTimestamp = nowLocalISO();
  const [form, setForm] = useState({
    borrowerName: '',
    borrowerIdNumber: '',
    itemId: '',
    quantity: 1,
    dateBorrowed: initialTimestamp.slice(0, 10),
    timeBorrowed: initialTimestamp.slice(11, 16),
    expectedReturnDate: addDaysISO(7),
    expectedReturnTime: initialTimestamp.slice(11, 16),
    remarks: '',
  });
  const [errors, setErrors] = useState({});
  const [serverError, setServerError] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    const currentTimestamp = nowLocalISO();
    setForm({
      borrowerName: '',
      borrowerIdNumber: '',
      itemId: '',
      quantity: 1,
      dateBorrowed: currentTimestamp.slice(0, 10),
      timeBorrowed: currentTimestamp.slice(11, 16),
      expectedReturnDate: addDaysISO(7),
      expectedReturnTime: currentTimestamp.slice(11, 16),
      remarks: '',
    });
    setErrors({});
    setServerError('');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const selected = useMemo(() => items.find((item) => item.id === form.itemId), [items, form.itemId]);

  const submit = async (event) => {
    event.preventDefault();
    setServerError('');
    const next = {};
    if (!form.borrowerName.trim() || form.borrowerName.trim().length < 2) next.borrowerName = "Enter the borrower's full name.";
    if (!form.borrowerIdNumber.trim()) next.borrowerIdNumber = "Enter the borrower's ID or reference.";
    if (!form.itemId) next.itemId = 'Select an item to borrow.';
    if (!Number.isInteger(Number(form.quantity)) || Number(form.quantity) < 1) next.quantity = 'Quantity must be at least 1.';
    if (selected && Number(form.quantity) > selected.quantity) next.quantity = `Only ${selected.quantity} ${selected.unit} available.`;
    if (!form.dateBorrowed) next.dateBorrowed = 'Set the borrowing date.';
    if (!form.timeBorrowed) next.timeBorrowed = 'Set the borrowing time.';
    if (!form.expectedReturnDate) next.expectedReturnDate = 'Set an expected return date.';
    if (!form.expectedReturnTime) next.expectedReturnTime = 'Set an expected return time.';
    if (
      form.dateBorrowed && form.timeBorrowed && form.expectedReturnDate && form.expectedReturnTime
      && `${form.expectedReturnDate}T${form.expectedReturnTime}` < `${form.dateBorrowed}T${form.timeBorrowed}`
    ) {
      next.expectedReturnDate = 'Return date and time cannot be before the borrowing date and time.';
    }
    setErrors(next);
    if (Object.keys(next).length) return;

    setSaving(true);
    try {
      await api.post('/borrows', {
        borrowerName: form.borrowerName.trim(),
        borrowerIdNumber: form.borrowerIdNumber.trim(),
        itemId: form.itemId,
        quantity: Number(form.quantity),
        dateBorrowed: `${form.dateBorrowed}T${form.timeBorrowed}`,
        expectedReturnDate: `${form.expectedReturnDate}T${form.expectedReturnTime}`,
        remarks: form.remarks,
      });
      onSaved('Borrowing recorded. The available stock has been updated.');
      onClose();
    } catch (error) {
      setServerError(error.message || 'Unable to record the borrowing.');
      if (error.details) {
        const next = {};
        error.details.forEach((detail) => { next[detail.field] = detail.message; });
        setErrors(next);
      }
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Record borrowed equipment"
      description="The borrowed quantity is deducted from available stock until the item is returned."
      size="wide"
      footer={
        <>
          <button type="button" className="btn btn-secondary" onClick={onClose} disabled={saving}>Cancel</button>
          <button type="submit" form="borrow-form" className="btn btn-primary" disabled={saving}>
            {saving && <span className="spinner" />} Record borrowing
          </button>
        </>
      }
    >
      <form id="borrow-form" onSubmit={submit} noValidate>
        <div className="form-grid">
          <div className="field">
            <label htmlFor="borrower-name">Borrower's name <span className="req">*</span></label>
            <input id="borrower-name" className={`input ${errors.borrowerName ? 'invalid' : ''}`} value={form.borrowerName} onChange={(event) => setForm({ ...form, borrowerName: event.target.value })} placeholder="e.g. Prof. Elena Santos" maxLength={100} />
            {errors.borrowerName && <span className="field-error">{errors.borrowerName}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrower-id">Borrower's ID / reference <span className="req">*</span></label>
            <input
              id="borrower-id"
              className={`input ${errors.borrowerIdNumber ? 'invalid' : ''}`}
              type="text"
              maxLength={40}
              value={form.borrowerIdNumber}
              onChange={(event) => setForm({ ...form, borrowerIdNumber: event.target.value })}
              placeholder="e.g. SEC-2024-0315"
              aria-describedby={errors.borrowerIdNumber ? 'borrower-id-error' : undefined}
              aria-invalid={Boolean(errors.borrowerIdNumber)}
            />
            {errors.borrowerIdNumber && <span id="borrower-id-error" className="field-error">{errors.borrowerIdNumber}</span>}
          </div>
          <div className="field span-2">
            <label htmlFor="borrow-item">Item to borrow <span className="req">*</span></label>
            <ItemSelect
              id="borrow-item"
              items={items}
              value={form.itemId}
              invalid={Boolean(errors.itemId)}
              onChange={(itemId) => setForm({ ...form, itemId })}
            />
            {errors.itemId && <span className="field-error">{errors.itemId}</span>}
            {selected && <span className="field-hint">{selected.itemCode} · {selected.category} · {selected.location || 'No location'}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrow-qty">Quantity <span className="req">*</span></label>
            <input id="borrow-qty" type="number" min={1} step={1} className={`input ${errors.quantity ? 'invalid' : ''}`} value={form.quantity} onChange={(event) => setForm({ ...form, quantity: event.target.value })} />
            {errors.quantity && <span className="field-error">{errors.quantity}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrow-remarks">Remarks</label>
            <input id="borrow-remarks" className="input" value={form.remarks} onChange={(event) => setForm({ ...form, remarks: event.target.value })} placeholder="Purpose or class/room" maxLength={300} />
          </div>
          <div className="field">
            <label htmlFor="borrow-date">Date borrowed <span className="req">*</span></label>
            <input id="borrow-date" type="date" className={`input ${errors.dateBorrowed ? 'invalid' : ''}`} value={form.dateBorrowed} max={todayISO()} onChange={(event) => setForm({ ...form, dateBorrowed: event.target.value })} />
            {errors.dateBorrowed && <span className="field-error">{errors.dateBorrowed}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrow-time">Borrowing time <span className="req">*</span></label>
            <input id="borrow-time" type="time" className={`input ${errors.timeBorrowed ? 'invalid' : ''}`} value={form.timeBorrowed} max={form.dateBorrowed === todayISO() ? nowLocalISO().slice(11, 16) : undefined} onChange={(event) => setForm({ ...form, timeBorrowed: event.target.value })} />
            {errors.timeBorrowed && <span className="field-error">{errors.timeBorrowed}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrow-return">Expected return date <span className="req">*</span></label>
            <input id="borrow-return" type="date" className={`input ${errors.expectedReturnDate ? 'invalid' : ''}`} value={form.expectedReturnDate} min={form.dateBorrowed} onChange={(event) => setForm({ ...form, expectedReturnDate: event.target.value })} />
            {errors.expectedReturnDate && <span className="field-error">{errors.expectedReturnDate}</span>}
          </div>
          <div className="field">
            <label htmlFor="borrow-return-time">Expected return time <span className="req">*</span></label>
            <input id="borrow-return-time" type="time" className={`input ${errors.expectedReturnTime ? 'invalid' : ''}`} value={form.expectedReturnTime} onChange={(event) => setForm({ ...form, expectedReturnTime: event.target.value })} />
            {errors.expectedReturnTime && <span className="field-error">{errors.expectedReturnTime}</span>}
          </div>
        </div>
        {serverError && <div className="login-error" style={{ marginTop: 12 }}>{serverError}</div>}
      </form>
    </Modal>
  );
}

export default function Borrowing() {
  const { user } = useAuth();
  const toast = useToast();
  const location = useLocation();
  const [searchParams] = useSearchParams();
  const [status, setStatus] = useState(() => {
    const requestedStatus = searchParams.get('status');
    return ['Borrowed', 'Overdue', 'Returned'].includes(requestedStatus) ? requestedStatus : 'All';
  });
  const [filters, setFilters] = useState(() => ({ search: searchParams.get('search') || '', from: '', to: '' }));
  const [page, setPage] = useState(1);
  const [data, setData] = useState(null);
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [modalOpen, setModalOpen] = useState(false);
  const [returnTarget, setReturnTarget] = useState(null);
  const [returnLoading, setReturnLoading] = useState(false);
  const [reloadKey, setReloadKey] = useState(0);

  const canManageBorrows = can(user?.role, 'borrows:create');
  const refresh = useCallback(() => setReloadKey((key) => key + 1), []);
  useDataSync(refresh);

  useEffect(() => {
    const requestedStatus = searchParams.get('status');
    setStatus(['Borrowed', 'Overdue', 'Returned'].includes(requestedStatus) ? requestedStatus : 'All');
    setPage(1);
  }, [location.key, searchParams]);

  useEffect(() => {
    api.get('/items', { limit: 100, borrowableOnly: true }).then((result) => setItems(result.items)).catch(() => setItems([]));
  }, [reloadKey]);

  useEffect(() => {
    let timer;
    const scheduleDailyRefresh = () => {
      const nextMidnight = new Date();
      nextMidnight.setHours(24, 0, 0, 0);
      timer = setTimeout(() => {
        refresh();
        scheduleDailyRefresh();
      }, nextMidnight.getTime() - Date.now());
    };

    scheduleDailyRefresh();
    return () => clearTimeout(timer);
  }, [refresh]);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const result = await api.get('/borrows', {
        status,
        search: filters.search,
        from: filters.from,
        to: filters.to,
        page,
        limit: LIMIT,
      });
      setData(result);
    } catch {
      setData(null);
    } finally {
      setLoading(false);
    }
  }, [status, filters, page]);

  useEffect(() => {
    const timer = setTimeout(load, 220);
    return () => clearTimeout(timer);
  }, [load, reloadKey]);

  const summary = data?.summary || {};

  const handleReturn = async () => {
    if (!returnTarget) return;
    setReturnLoading(true);
    try {
      await api.post(`/borrows/${returnTarget.id}/return`);
      toast.success(`Return recorded for ${returnTarget.borrowerName}.`);
      setReturnTarget(null);
      refresh();
    } catch (error) {
      toast.error(error.message || 'Unable to record the return.');
    } finally {
      setReturnLoading(false);
    }
  };

  return (
    <>
      <PageHeader
        title="Borrowing & Returns"
        description="Track school equipment released to students and faculty. Available stock is deducted when borrowed and restored when returned."
      >
        {canManageBorrows && (
          <button type="button" className="btn btn-primary" onClick={() => setModalOpen(true)}>
            <Plus size={15} /> Record borrowing
          </button>
        )}
      </PageHeader>

      <div className="grid grid-stats grid-stats-4" style={{ marginBottom: 14 }}>
        {[
          {
            filter: 'Borrowed',
            label: 'Active Borrowings',
            value: summary.Borrowed?.count || 0,
            sub: `${formatNumber(summary.Borrowed?.quantity || 0)} units currently out`,
            icon: ClipboardList,
          },
          {
            filter: 'Overdue',
            label: 'Overdue',
            value: data?.overdueCount || 0,
            sub: 'Past the expected return date',
            icon: Clock,
          },
          {
            filter: 'Returned',
            label: 'Returned',
            value: summary.Returned?.count || 0,
            sub: `${formatNumber(summary.Returned?.quantity || 0)} units returned`,
            icon: CheckCircle2,
          },
          {
            filter: 'All',
            label: 'Total Records',
            value: data?.summaryTotal || 0,
            sub: 'All borrowing records',
            icon: RotateCcw,
          },
        ].map((card) => {
          const Icon = card.icon;
          const active = status === card.filter;
          return (
            <button
              type="button"
              key={card.filter}
              className="filter-stat"
              aria-pressed={active}
              aria-label={`Filter by ${card.label}`}
              onClick={() => { setStatus(active && card.filter !== 'All' ? 'All' : card.filter); setPage(1); }}
            >
              <div className="stat-top">
                <div>
                  <div className="stat-label-row">
                    <div className="stat-label">{card.label}</div>
                    {active && <span className="fs-flag">Filtering</span>}
                  </div>
                  <div className="stat-value">{formatNumber(card.value)}</div>
                </div>
                <div className="stat-icon">
                  <Icon size={17} strokeWidth={1.9} />
                </div>
              </div>
              <div className="stat-sub">{card.sub}</div>
            </button>
          );
        })}
      </div>

      <SectionCard className="flush">
        <div className="filters">
          <div className="input-icon-wrap search">
            <Search size={15} />
            <input className="input" placeholder="Search borrower, ID, item or reference…" value={filters.search} onChange={(event) => { setFilters({ ...filters, search: event.target.value }); setPage(1); }} aria-label="Search borrowing records" />
          </div>
          <input type="date" className="input" style={{ width: 'auto' }} value={filters.from} onChange={(event) => { setFilters({ ...filters, from: event.target.value }); setPage(1); }} aria-label="From date" />
          <input type="date" className="input" style={{ width: 'auto' }} value={filters.to} onChange={(event) => { setFilters({ ...filters, to: event.target.value }); setPage(1); }} aria-label="To date" />
          {(filters.search || filters.from || filters.to || status !== 'All') && (
            <button type="button" className="btn btn-ghost btn-sm" onClick={() => { setFilters({ search: '', from: '', to: '' }); setStatus('All'); setPage(1); }}>
              <FilterX size={14} /> Clear
            </button>
          )}
          <div className="spacer" />
          <span className="filter-count">{loading ? 'Loading…' : `${data?.total || 0} record(s)`}</span>
        </div>

        {loading ? (
          <LoadingState label="Loading borrowing records…" rows={6} columns={6} />
        ) : !data?.borrows?.length ? (
          <EmptyState
            icon={ClipboardList}
            title="No borrowing records found"
            description="Record borrowed equipment to track who has it, when it is due and when it was returned."
            action={canManageBorrows ? <button type="button" className="btn btn-primary btn-sm" onClick={() => setModalOpen(true)}><Plus size={14} /> Record borrowing</button> : null}
          />
        ) : (
          <>
            <div className="table-wrap">
              <table className="data">
                <thead>
                  <tr>
                    <th>Reference</th>
                    <th>Borrower</th>
                    <th>Item</th>
                    <th className="num">Qty</th>
                    <th>Date borrowed</th>
                    <th>Expected return</th>
                    <th>Status</th>
                    <th className="text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {data.borrows.map((borrow) => (
                    <tr key={borrow.id} className={borrow.displayStatus === 'Overdue' ? 'is-low' : ''}>
                      <td>
                        <div className="mono tiny">{borrow.reference}</div>
                        <div className="cell-sub">{borrow.recordedBy?.name ? `by ${borrow.recordedBy.name}` : ''}</div>
                      </td>
                      <td>
                        <div className="cell-main">{borrow.borrowerName}</div>
                        <div className="cell-sub">{borrow.borrowerIdNumber}</div>
                      </td>
                      <td>
                        <div className="cell-main">{borrow.itemName}</div>
                        <div className="cell-sub mono">{borrow.itemCode}{borrow.itemCondition ? ` · ${borrow.itemCondition}` : ''}</div>
                      </td>
                      <td className="num"><strong>{formatNumber(borrow.quantity)}</strong> <span className="tiny muted">{borrow.unit}</span></td>
                      <td className="nowrap">{formatDateTime(borrow.dateBorrowed)}</td>
                      <td className="nowrap">
                        <span style={{ display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                          <CalendarClock size={12} style={{ color: 'var(--muted-light)' }} />
                          {formatDateTime(borrow.expectedReturnDate)}
                        </span>
                        {borrow.displayStatus === 'Overdue' && (
                          <div className="cell-sub overdue-duration">
                            {borrow.overdueDays} {borrow.overdueDays === 1 ? 'day' : 'days'} overdue
                          </div>
                        )}
                        {borrow.actualReturnDate && <div className="cell-sub">Returned {formatDateTime(borrow.actualReturnDate)}</div>}
                      </td>
                      <td><BorrowStatusBadge status={borrow.displayStatus} /></td>
                      <td className="actions text-right">
                        {borrow.displayStatus !== 'Returned' && canManageBorrows ? (
                          <button type="button" className="btn btn-secondary btn-sm" onClick={() => setReturnTarget(borrow)}>
                            <Undo2 size={13} /> Return
                          </button>
                        ) : (
                          <span className="tiny muted">{borrow.displayStatus === 'Returned' ? 'Completed' : 'No action'}</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination page={data.page} pages={data.pages} total={data.total} limit={LIMIT} onPageChange={setPage} label="records" />
          </>
        )}
      </SectionCard>

      <BorrowModal open={modalOpen} onClose={() => setModalOpen(false)} items={items} onSaved={(message) => { toast.success(message); refresh(); }} />

      <ConfirmDialog
        open={Boolean(returnTarget)}
        onClose={() => setReturnTarget(null)}
        onConfirm={handleReturn}
        title="Record item return"
        message={`Confirm that ${returnTarget?.borrowerName} returned ${returnTarget?.quantity} ${returnTarget?.unit || 'unit(s)'} of ${returnTarget?.itemName}. The quantity will be added back to the available stock.`}
        confirmLabel="Record return"
        tone="info"
        loading={returnLoading}
      />
    </>
  );
}
