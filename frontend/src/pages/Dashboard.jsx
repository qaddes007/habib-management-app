import { useEffect, useState, useCallback, useRef } from 'react'
import { Link } from 'react-router-dom'
import { api, fmt, CAT_LABELS, isApiOnline } from '../api/client'
import { useAutoRefresh } from '../hooks/useLiveSync'

const EXPENSE_CATEGORIES = ['All', 'Food', 'General', 'Utility Bills', 'Transport', 'Salaries', 'Material Sheets', 'Tools', 'Others', 'Bill-linked personal costs']

function getPeriodDates(period) {
  const now = new Date()
  const to = now.toISOString().slice(0, 10)
  if (period === 'weekly') {
    const dow = now.getDay()
    const saturdayOffset = dow === 6 ? 0 : dow === 0 ? 1 : dow + 1
    const start = new Date(now)
    start.setDate(now.getDate() - saturdayOffset)
    return { from: start.toISOString().slice(0, 10), to }
  }
  if (period === 'monthly') {
    return { from: `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`, to }
  }
  return { from: to, to }
}

function StatusBadge({ status }) {
  // PARTIAL shown as UNPAID (red); PAID green
  const display = status === 'PAID' ? 'PAID' : 'UNPAID'
  const cls = status === 'PAID' ? 'badge-paid' : 'badge-unpaid'
  return <span className={`badge ${cls}`}>{display}</span>
}

function getSnapshotSavedAt(cacheKey) {
  try {
    return JSON.parse(localStorage.getItem(cacheKey) || 'null')?.savedAt || null
  } catch {
    return null
  }
}

export default function Dashboard({ toast }) {
  const [period, setPeriod] = useState('range')
  const today = new Date().toISOString().slice(0, 10)
  const [dateFrom, setDateFrom] = useState(today)
  const [dateTo, setDateTo] = useState(today)
  const cacheKey = `habib-dashboard:${window.appSecurity?.apiBaseUrl || '/api'}:${period}:${dateFrom}:${dateTo}`
  const [snapshot, setSnapshot] = useState(() => {
    try {
      return JSON.parse(localStorage.getItem(cacheKey) || 'null')
    } catch {
      return null
    }
  })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [dashboardBlurred, setDashboardBlurred] = useState(true)
  const [expenseModal, setExpenseModal] = useState(false)
  const [expenseCategory, setExpenseCategory] = useState('All')
  const [expenseRows, setExpenseRows] = useState([])
  const [expenseTotal, setExpenseTotal] = useState(0)
  const [expenseLoading, setExpenseLoading] = useState(false)
  const [unpaidModal, setUnpaidModal] = useState(false)
  const [unpaidBills, setUnpaidBills] = useState([])
  const [unpaidLoading, setUnpaidLoading] = useState(false)
  const requestId = useRef(0)

  const load = useCallback(async () => {
    const currentRequest = ++requestId.current
    setError('')
    setLoading(true)
    try {
      let result = await api.report(period, dateFrom, dateTo)
      if (currentRequest !== requestId.current) return
      if (!isApiOnline()) {
        try {
          const reportSummary = await api.report('daily')
          if (currentRequest !== requestId.current) return
          if (Array.isArray(reportSummary.month_profits)) {
            result = { ...result, month_profits: reportSummary.month_profits }
          }
        } catch {}
      }
      const nextSnapshot = {
        data: result,
        savedAt: isApiOnline() ? new Date().toISOString() : getSnapshotSavedAt(cacheKey),
      }
      setSnapshot(nextSnapshot)
      localStorage.setItem(cacheKey, JSON.stringify(nextSnapshot))
    } catch (e) {
      if (currentRequest !== requestId.current) return
      setError(e.message)
      toast(e.message, true)
    } finally {
      if (currentRequest === requestId.current) setLoading(false)
    }
  }, [cacheKey, period, dateFrom, dateTo, toast])

  useEffect(() => {
    try {
      setSnapshot(JSON.parse(localStorage.getItem(cacheKey) || 'null'))
    } catch {
      setSnapshot(null)
    }
    load()
    return () => { requestId.current += 1 }
  }, [cacheKey, load])
  useAutoRefresh(load)

  const data = snapshot?.data
  const r = data?.revenue || {}
  const monthProfits = data?.month_profits || []
  const previousMonthProfit = Number(monthProfits[0]?.monthly_profit) || 0
  const cumulativePreviousProfit = monthProfits[0]?.profit ?? 0
  const currentMonthReceived = Number(data?.current_month_received) || 0
  const currentMonthExpenses = Number(data?.current_month_expenses) || 0
  const grandTotal = (Number(cumulativePreviousProfit) || 0) + currentMonthReceived
  const currentMonthProfit = grandTotal - currentMonthExpenses

  useEffect(() => {
    if (!expenseModal) return
    let active = true
    const now = new Date()
    const from = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`
    const to = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
    setExpenseLoading(true)
    setExpenseRows([])
    setExpenseTotal(0)
    api.listExpenses('all', from, to, expenseCategory)
      .then(d => {
        if (!active) return
        setExpenseRows(d.data || [])
        setExpenseTotal(d.total || 0)
      })
      .catch(e => { if (active) toast(e.message, true) })
      .finally(() => { if (active) setExpenseLoading(false) })
    return () => { active = false }
  }, [expenseModal, expenseCategory, toast])

  useEffect(() => {
    if (!unpaidModal) return
    let active = true
    setUnpaidLoading(true)
    const fetchPages = async () => {
      const allBills = []
      let page = 1
      let total = 0
      do {
        const result = await api.listBills({ status: 'UNPAID', page, limit: 100 })
        allBills.push(...(result.data || []))
        total = Number(result.total) || 0
        page += 1
      } while (allBills.length < total)
      if (active) setUnpaidBills(allBills)
    }
    fetchPages()
      .catch(e => toast(e.message, true))
      .finally(() => { if (active) setUnpaidLoading(false) })
    return () => { active = false }
  }, [unpaidModal, toast])

  return (
    <>
      {error && (
        <div className="container" role="status">
          <div className="card" style={{ marginBottom: 0 }}>
            <strong>Dashboard offline.</strong>{' '}
            {snapshot?.savedAt
              ? `The last saved data is from ${new Date(snapshot.savedAt).toLocaleString('en-PK')}.`
              : snapshot?.data
                ? 'Showing dashboard data saved on this computer.'
                : 'There is no saved dashboard data on this computer yet.'}
            {' '}Data will refresh automatically when the internet or Tailscale connection is restored.
            <button className="btn btn-blue btn-sm" style={{ marginLeft: 12 }} onClick={load} disabled={loading}>
              {loading ? 'Loading…' : 'Try Again'}
            </button>
          </div>
        </div>
      )}
      <div className="dashboard-privacy-control">
        <button
          type="button"
          className="btn btn-ghost btn-sm"
          aria-label={dashboardBlurred ? 'Show dashboard values' : 'Blur dashboard values'}
          aria-pressed={dashboardBlurred}
          title={dashboardBlurred ? 'Show dashboard values' : 'Blur dashboard values'}
          onClick={() => setDashboardBlurred(previous => !previous)}
        >
          <span aria-hidden="true">&#128065;</span>
        </button>
      </div>
      <div className={`stats-bar dashboard-sensitive${dashboardBlurred ? ' dashboard-sensitive-blurred' : ''}`}>
        <div className="stat-card"><div className="label">Bills (This Month)</div><div className="value">{data ? data.current_month_bill_count ?? 0 : '—'}</div></div>

        <div className="stat-card">
          <div className="label">Previous Profit</div>
          <div className="value">{data ? fmt(previousMonthProfit) : '—'}</div>
        </div>

        <div className="stat-card green">
          <div className="label">Sale - Received (This Month)</div>
          <div className="value">{data ? fmt(data.current_month_received) : '—'}</div>
          {data && <small className="text-muted">Add Profit: {fmt(data.current_month_add_profit)}</small>}
        </div>
        <div className="stat-card green"><div className="label">Grand Total</div><div className="value">{data ? fmt(grandTotal) : '—'}</div></div>
        <button type="button" className="stat-card red" onClick={() => setUnpaidModal(true)} style={{ cursor: 'pointer', textAlign: 'left', border: 0 }}>
          <div className="label">Sale - Unpaid</div>
          <div className="value">{data ? fmt(data.all_time_remaining) : '—'}</div>
        </button>

        <button type="button" className="stat-card" onClick={() => setExpenseModal(true)} style={{ cursor: 'pointer', textAlign: 'left', border: '0' }}>
          <div className="label">Expenses (This Month)</div>
          <div className="value">{data ? fmt(data.current_month_expenses) : '—'}</div>
        </button>

        <div className="stat-card green"><div className="label">Last Profit (This Month)</div><div className="value">{data ? fmt(currentMonthProfit) : '—'}</div></div>
      </div>

      {expenseModal && (
        <div className="modal-overlay" onClick={e => e.target === e.currentTarget && setExpenseModal(false)}>
          <div className="modal" style={{ width: 'min(760px, calc(100vw - 32px))', maxHeight: '80vh', overflow: 'auto' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12 }}>
              <h2 style={{ margin: 0 }}>Expenses</h2>
              <button className="btn btn-ghost btn-sm" onClick={() => setExpenseModal(false)}>Close</button>
            </div>
            <div className="btn-group" style={{ margin: '14px 0', flexWrap: 'wrap' }}>
              {EXPENSE_CATEGORIES.map(category => (
                <button key={category} type="button"
                  className={`btn btn-sm ${expenseCategory === category ? 'btn-primary' : 'btn-ghost'}`}
                  onClick={() => setExpenseCategory(category)}>{category}</button>
              ))}
            </div>
            <div style={{ fontWeight: 800, color: 'var(--text-orange)', marginBottom: 10 }}>
              {expenseCategory} Total: {fmt(expenseTotal)}
            </div>
            <div className="table-wrap">
              <table>
                <thead><tr><th>Date</th><th>Description</th><th>Category</th><th>Amount</th></tr></thead>
                <tbody>
                  {expenseLoading && <tr><td colSpan={4} className="loading">Loading…</td></tr>}
                  {!expenseLoading && expenseRows.length === 0 && <tr><td colSpan={4} className="empty-state">No expenses this month</td></tr>}
                  {expenseRows.map(row => (
                    <tr key={`${row.expense_type}-${row.id}`}>
                      <td>{row.expense_date}</td>
                      <td>{row.description}</td>
                      <td>{row.category || (row.expense_type === 'personal' ? 'Food' : 'General')}</td>
                      <td>{fmt(row.amount)}</td>
                    </tr>
                  ))}
                  {expenseRows.length > 0 && (
                    <tr className="statement-total"><td colSpan={3}>TOTAL</td><td>{fmt(expenseTotal)}</td></tr>
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}

      {unpaidModal && (
        <div className="modal-overlay" onClick={e => e.target === e.currentTarget && setUnpaidModal(false)}>
          <div className="modal" style={{ width: 'min(900px, calc(100vw - 32px))', maxHeight: '82vh', overflow: 'auto' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12 }}>
              <h2 style={{ margin: 0 }}>Unpaid Bills</h2>
              <button className="btn btn-ghost btn-sm" onClick={() => setUnpaidModal(false)}>Close</button>
            </div>
            <div className="table-wrap" style={{ marginTop: 14 }}>
              <table>
                <thead><tr><th>Bill #</th><th>Client</th><th>Bill Total</th><th>Received</th><th>Remaining</th><th>Date</th><th></th></tr></thead>
                <tbody>
                  {unpaidLoading && <tr><td colSpan={7} className="loading">Loading…</td></tr>}
                  {!unpaidLoading && unpaidBills.length === 0 && <tr><td colSpan={7} className="empty-state">No unpaid bills</td></tr>}
                  {unpaidBills.map(bill => (
                    <tr key={bill.id}>
                      <td><strong>#{bill.sr_no}</strong></td>
                      <td>{bill.client_name}</td>
                      <td>{fmt(bill.net_total)}</td>
                      <td>{fmt(bill.paid_amount)}</td>
                      <td className="red">{fmt(bill.remaining_balance)}</td>
                      <td>{String(bill.created_at || '').slice(0, 16)}</td>
                      <td><Link to={`/bills/${bill.id}`} className="btn btn-blue btn-sm" onClick={() => setUnpaidModal(false)}>View</Link></td>
                    </tr>
                  ))}
                  {!unpaidLoading && unpaidBills.length > 0 && (
                    <tr className="statement-total">
                      <td colSpan={4}>TOTAL DUE ({unpaidBills.length} bills)</td>
                      <td>{fmt(unpaidBills.reduce((sum, bill) => sum + (Number(bill.remaining_balance) || 0), 0))}</td>
                      <td colSpan={2}></td>
                    </tr>
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}

      <div className={`container dashboard-sensitive${dashboardBlurred ? ' dashboard-sensitive-blurred' : ''}`}>
        <div className="page-title">
          <span>📊 Overview</span>
          <div className="btn-group">
            <input type="date" value={dateFrom} onChange={e => setDateFrom(e.target.value)}
              style={{ background: 'var(--entry-bg)', border: '1px solid var(--border)', color: 'var(--text)', padding: '7px 10px', borderRadius: 7 }} />
            <input type="date" value={dateTo} onChange={e => setDateTo(e.target.value)}
              style={{ background: 'var(--entry-bg)', border: '1px solid var(--border)', color: 'var(--text)', padding: '7px 10px', borderRadius: 7 }} />
            <button type="button" className="btn btn-ghost btn-sm" onClick={() => {
              setPeriod('range')
              if (dateFrom > dateTo) { setDateTo(dateFrom) }
            }}>Apply</button>
          </div>
        </div>

        <div className="card">
          <div className="card-header"><h3>Recent Bills</h3></div>
          <div className="table-wrap">
            <table>
              <thead>
                <tr><th>SR#</th><th>Client</th><th>Net Total</th><th>Status</th><th>Date</th><th></th></tr>
              </thead>
              <tbody>
                {(data?.recent_bills || []).length === 0 && (
                  <tr><td colSpan={6} className="empty-state">
                    {data ? 'No bills in this period' : 'No offline dashboard snapshot saved on this laptop'}
                  </td></tr>
                )}
                {(data?.recent_bills || []).map(b => (
                  <tr key={b.id}>
                    <td><strong>{b.pending ? 'PENDING' : `#${b.sr_no}`}</strong></td>
                    <td>{b.client_name}</td>
                    <td>{fmt(b.net_total)}</td>
                    <td><StatusBadge status={b.payment_status} /></td>
                    <td>{b.created_at?.slice(0, 16)}</td>
                    <td><Link to={`/bills/${b.id}`} className="btn btn-blue btn-sm">View</Link></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>

        <div className="grid-2">
          <div className="card">
            <div className="card-header"><h3>By Category</h3></div>
            <table>
              <thead><tr><th>Category</th><th>Items</th><th>Amount</th></tr></thead>
              <tbody>
                {(data?.by_category || []).map((c, i) => (
                  <tr key={i}>
                    <td>{CAT_LABELS[c.bill_category] || c.bill_category}</td>
                    <td>{c.items}</td>
                    <td>{fmt(c.amount)}</td>
                  </tr>
                ))}
                {!(data?.by_category || []).length && <tr><td colSpan={3}>No data</td></tr>}
              </tbody>
            </table>
          </div>
          <div className="card">
            <div className="card-header"><h3>Material Usage</h3></div>
            <table>
              <thead><tr><th>Material</th><th>Gauge</th><th>Size</th><th>Area</th><th>Items</th></tr></thead>
              <tbody>
                {(data?.material_usage || []).map((m, i) => (
                  <tr key={i}>
                    <td>{m.material}</td>
                    <td>{m.gauge}</td>
                    <td>{m.sheet_size}</td>
                    <td>{Number(m.total_area).toFixed(2)} sqft</td>
                    <td>{m.items}</td>
                  </tr>
                ))}
                {!(data?.material_usage || []).length && <tr><td colSpan={5}>No data</td></tr>}
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </>
  )
}
