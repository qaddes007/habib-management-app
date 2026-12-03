import { useEffect, useState, useCallback, useRef } from 'react'
import { api, fmt } from '../api/client'
import { useAutoRefresh } from '../hooks/useLiveSync'

const today = () => new Date().toISOString().slice(0, 10)
const EXPENSE_CATEGORIES = ['All', 'Food', 'General', 'Utility Bills', 'Transport', 'Salaries', 'Material Sheets', 'Tools', 'Others']

function ExpensePanel({ type, title, toast }) {
  const [from, setFrom] = useState(today())
  const [to, setTo] = useState(today())
  const [rows, setRows] = useState([])
  const [total, setTotal] = useState(0)
  const [desc, setDesc] = useState('')
  const [amount, setAmount] = useState('')
  const [date, setDate] = useState(today())
  const [cat, setCat] = useState('General')
  const [categoryFilter, setCategoryFilter] = useState('All')
  const [editId, setEditId] = useState(null)
  const [editType, setEditType] = useState(null)
  const requestId = useRef(0)

  const load = useCallback(() => {
    const currentRequest = ++requestId.current
    api.listExpenses(type, from, to, categoryFilter)
      .then(d => {
        if (currentRequest !== requestId.current) return
        setRows(d.data || [])
        setTotal(d.total || 0)
      })
      .catch(e => {
        if (currentRequest === requestId.current) toast(e.message, true)
      })
  }, [type, from, to, categoryFilter])

  useEffect(() => {
    load()
    return () => { requestId.current += 1 }
  }, [load])
  useAutoRefresh(load)

  const resetForm = () => {
    setDesc('')
    setAmount('')
    setDate(today())
    setCat('General')
    setEditId(null)
    setEditType(null)
  }

  const startEdit = (e) => {
    setEditId(e.id)
    setEditType(e.expense_type || null)
    setDesc(e.description || '')
    setAmount(String(e.amount ?? ''))
    setDate(e.expense_date || today())
    setCat(e.category || 'General')
  }

  const save = async () => {
    if (!desc.trim() || !(parseFloat(amount) > 0)) {
      toast('Description and amount required', true)
      return
    }
    try {
      const body = {
        description: desc.trim(),
        amount: parseFloat(amount),
        expense_date: date,
        category: cat,
      }
      const actualType = editType || (type === 'all' ? (cat === 'Food' ? 'personal' : 'business') : type)
      if (editId) {
        const result = await api.updateExpense(actualType, { ...body, id: editId })
        toast(result.pending ? 'Expense update saved on this laptop; it will sync later.' : 'Expense updated')
      } else {
        const result = await api.addExpense(actualType, body)
        toast(result.pending ? 'Expense saved on this laptop; it will sync later.' : 'Expense added')
      }
      resetForm()
      load()
    } catch (e) {
      toast(e.message, true)
    }
  }

  const del = async (id) => {
    if (!confirm('Delete this expense?')) return
    try {
      const result = await api.deleteExpense(type === 'all' ? (rows.find(r => r.id === id)?.expense_type || 'business') : type, id)
      toast(result.pending ? 'Expense deletion saved on this laptop; it will sync later.' : 'Deleted')
      if (editId === id) resetForm()
      load()
    } catch (e) {
      toast(e.message, true)
    }
  }

  const printStatement = () => {
    const body = document.body
    body.dataset.printExpenseType = type
    body.dataset.printExpenseCategory = categoryFilter
    const clearPrintTarget = () => {
      if (body.dataset.printExpenseType === type) delete body.dataset.printExpenseType
      delete body.dataset.printExpenseCategory
    }
    window.addEventListener('afterprint', clearPrintTarget, { once: true })
    window.print()
  }

  return (
    <div className="card expense-panel print-statement" data-expense-type={type}>
      <div className="card-header">
        <h3>{title}</h3>
        <div className="btn-group">
          <span className="text-gold">{fmt(total)}</span>
          <button className="btn btn-blue btn-sm no-print" onClick={printStatement}>🖨️ Print Statement</button>
        </div>
      </div>
      <p className="print-only">Statement period: {from} to {to}</p>
      <p className="print-only">Category: {categoryFilter}</p>
      <div className="form-grid mb-2 no-print">
        <div className="form-group">
          <label>Description</label>
          <input value={desc} onChange={e => setDesc(e.target.value)} placeholder="e.g. Electricity" />
        </div>
        <div className="form-group">
          <label>Amount</label>
          <input type="number" value={amount} onChange={e => setAmount(e.target.value)} min="0" step="0.01" />
        </div>
        {(type === 'business' || type === 'all') && (
          <div className="form-group">
            <label>Category</label>
            <select value={cat} onChange={e => setCat(e.target.value)}>
              {EXPENSE_CATEGORIES.filter(category => category !== 'All').map(category => <option key={category}>{category}</option>)}
            </select>
          </div>
        )}
        <div className="form-group">
          <label>Date</label>
          <input type="date" value={date} onChange={e => setDate(e.target.value)} />
        </div>
      </div>
      {type === 'all' && (
        <div className="btn-group mb-2 no-print" style={{ flexWrap: 'wrap' }}>
          {EXPENSE_CATEGORIES.map(category => (
            <button key={category} type="button"
              className={`btn btn-sm ${categoryFilter === category ? 'btn-primary' : 'btn-ghost'}`}
              onClick={() => setCategoryFilter(category)}>{category}</button>
          ))}
        </div>
      )}
      <div className="btn-group mb-2 no-print" style={{ justifyContent: 'space-between' }}>
        <div className="btn-group">
          <button className="btn btn-orange btn-sm" onClick={save}>
            {editId ? '💾 Update' : '+ Add'}
          </button>
          {editId && (
            <button className="btn btn-ghost btn-sm" onClick={resetForm}>Cancel</button>
          )}
        </div>
        <div className="btn-group">
          <input type="date" value={from} onChange={e => setFrom(e.target.value)}
            style={{ background: 'var(--entry-bg)', border: '1px solid var(--border)', color: 'var(--text)', padding: '6px 10px', borderRadius: 7 }} />
          <input type="date" value={to} onChange={e => setTo(e.target.value)}
            style={{ background: 'var(--entry-bg)', border: '1px solid var(--border)', color: 'var(--text)', padding: '6px 10px', borderRadius: 7 }} />
        </div>
      </div>
      <div className="table-wrap">
        <table>
          <thead>
            <tr><th>Date</th><th>Description</th>{(type === 'business' || type === 'all') && <th>Category</th>}<th>Amount</th><th className="no-print">Actions</th></tr>
          </thead>
          <tbody>
            {rows.length === 0 && <tr><td colSpan={(type === 'business' || type === 'all') ? 5 : 4} className="empty-state">No expenses</td></tr>}
            {rows.map(e => (
              <tr key={e.id} style={editId === e.id ? { background: 'rgba(249,115,22,0.12)' } : undefined}>
                <td>{e.expense_date}</td>
                <td>{e.description}{e.pending && <span className="badge badge-unpaid" style={{ marginLeft: 8 }}>Pending sync</span>}</td>
                {(type === 'business' || type === 'all') && <td>{e.category || (e.expense_type === 'personal' ? 'Food' : '—')}</td>}
                <td>{fmt(e.amount)}</td>
                <td className="btn-group no-print">
                  <button className="btn btn-blue btn-sm" onClick={() => startEdit(e)}>Edit</button>
                  <button className="btn btn-red btn-sm" onClick={() => del(e.id)}>Del</button>
                </td>
              </tr>
            ))}
            <tr className="statement-total">
              <td colSpan={(type === 'business' || type === 'all') ? 3 : 2}>TOTAL ({rows.length} entries)</td>
              <td>{fmt(total)}</td>
              <td className="no-print"></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  )
}

export default function Expenses({ toast }) {
  return (
    <div className="container">
      <div className="page-title"><span>💸 Expenses</span></div>
      <ExpensePanel type="all" title="All Expenses" toast={toast} />
    </div>
  )
}
