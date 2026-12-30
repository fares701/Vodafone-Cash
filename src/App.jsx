
import { useEffect, useState } from 'react'

const api = async (url, options = {}) => {
  const res = await fetch('/api' + url, {
    credentials: 'include',
    ...options
  })

  const data = await res.json()

  if (!res.ok) {
    throw new Error(data.error || 'Request failed')
  }

  return data
}

const json = (method, body) => ({
  method,
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify(body)
})

function ReceiptImage({ id }) {
  return (
    <div style={{ marginTop: 12 }}>
      <img
        src={`/api/receipt-image/${id}`}
        alt={`Uploaded receipt ${id}`}
        loading="lazy"
        style={{
          display: 'block',
          width: '100%',
          maxWidth: 320,
          maxHeight: 420,
          objectFit: 'contain',
          borderRadius: 12,
          border: '1px solid #ddd',
          background: '#f7f7f7'
        }}
        onError={e => {
          e.currentTarget.style.display = 'none'
          e.currentTarget.nextSibling.style.display = 'block'
        }}
      />
      <small style={{ display: 'none', color: '#b45309' }}>
        Receipt image could not be loaded. Check the backend image endpoint and upload folder.
      </small>
    </div>
  )
}

function PublicReceiptImage({ id }) {
  return (
    <div style={{ marginTop: 14 }}>
      <img
        src={`/api/public/receipt-image/${id}`}
        alt={`Verified payment receipt ${id}`}
        loading="lazy"
        style={{
          display: 'block',
          width: '100%',
          maxWidth: 360,
          maxHeight: 440,
          objectFit: 'contain',
          borderRadius: 12,
          border: '1px solid #ddd',
          background: '#f7f7f7'
        }}
        onError={e => {
          e.currentTarget.style.display = 'none'
          e.currentTarget.nextSibling.style.display = 'block'
        }}
      />
      <small style={{ display: 'none', color: '#b45309' }}>
        Receipt image unavailable.
      </small>
    </div>
  )
}

function PublicTransactionDetails({ receipt }) {
  return (
    <div style={{
      marginTop: 14,
      padding: 14,
      border: '1px solid #d1d5db',
      borderRadius: 10,
      background: '#f8fafc'
    }}>
      <b>Matched Vodafone Cash transaction</b>

      <div style={{
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit,minmax(190px,1fr))',
        gap: 9,
        marginTop: 10
      }}>
        <small>Transaction ID: {receipt.matched_transaction_id ?? '—'}</small>
        <small>External transaction ID: {receipt.transaction_external_id ?? '—'}</small>
        <small>Transaction reference: {receipt.transaction_reference ?? '—'}</small>
        <small>
          Transaction amount: {
            receipt.transaction_amount != null
              ? `${Number(receipt.transaction_amount).toFixed(2)} EGP`
              : '—'
          }
        </small>
        <small>Received at: {receipt.transaction_received_at ?? '—'}</small>
        <small>Source: {receipt.transaction_source ?? '—'}</small>
      </div>
    </div>
  )
}

function TransactionDetails({ receipt }) {
  if (receipt.status !== 'verified') return null

  return (
    <div style={{
      marginTop: 12,
      padding: 12,
      border: '1px solid #d1d5db',
      borderRadius: 10,
      background: '#f8fafc'
    }}>
      <b>Matched transaction details</b>

      <div style={{
        display: 'grid',
        gridTemplateColumns: 'repeat(auto-fit,minmax(190px,1fr))',
        gap: 8,
        marginTop: 8
      }}>
        <small>Database transaction ID: {receipt.matched_transaction_id ?? '—'}</small>
        <small>External transaction ID: {receipt.transaction_external_id ?? '—'}</small>
        <small>Transaction reference: {receipt.transaction_reference ?? '—'}</small>
        <small>
          Transaction amount: {
            receipt.transaction_amount != null
              ? `${Number(receipt.transaction_amount).toFixed(2)} EGP`
              : '—'
          }
        </small>
        <small>Received at: {receipt.transaction_received_at ?? '—'}</small>
        <small>Source: {receipt.transaction_source ?? '—'}</small>
        <small>Verified at: {receipt.reviewed_at ?? '—'}</small>
      </div>
    </div>
  )
}

export default function App() {
  const [me, setMe] = useState(null)
  const [page, setPage] = useState('public')

  const [message, setMessage] = useState('')
  const [error, setError] = useState('')

  const [publicRows, setPublicRows] = useState([])
  const [mine, setMine] = useState([])
  const [pending, setPending] = useState([])
  const [transactions, setTransactions] = useState([])

  const [auth, setAuth] = useState({
    username: '',
    password: ''
  })

  const [receipt, setReceipt] = useState({
    amount: '',
    reference: '',
    file: null
  })

  const [tx, setTx] = useState({
    external_id: '',
    reference: '',
    amount: '',
    received_at: new Date().toISOString().slice(0, 16)
  })

  const [busy, setBusy] = useState(false)
  const [uploadResult, setUploadResult] = useState('')

  // Refresh displayed information.
  const refresh = async (user = me) => {
    try {
      const p = await api('/public/transactions')
      setPublicRows(p.transactions)

      if (user) {
        const m = await api('/my-receipts')
        setMine(m.receipts)

        if (user.role === 'admin') {
          const [r, t] = await Promise.all([
            api('/admin/receipts'),
            api('/admin/transactions')
          ])

          setPending(r.receipts)
          setTransactions(t.transactions)
        }
      }
    } catch (e) {
      setError(e.message)
    }
  }

  // Load current user and public transactions.
  useEffect(() => {
    api('/me')
      .then(x => {
        setMe(x.user)
        refresh(x.user)
      })
      .catch(() => {})

    api('/public/transactions')
      .then(x => setPublicRows(x.transactions))
      .catch(() => {})
  }, [])

  // Common action handler.
  const run = async fn => {
    setBusy(true)
    setError('')
    setMessage('')

    try {
      await fn()
    } catch (e) {
      setError(e.message)
    } finally {
      setBusy(false)
    }
  }

  // Login.
  const login = async e => {
    e.preventDefault()

    await run(async () => {
      const x = await api('/login', json('POST', auth))

      setMe(x.user)
      setPage('public')
      setMessage('Welcome back.')

      await refresh(x.user)
    })
  }

  // Register.
  const register = async e => {
    e.preventDefault()

    await run(async () => {
      await api('/register', json('POST', auth))

      setMessage('Account created. Log in now.')
      setPage('login')
    })
  }

  // Logout.
  const logout = async () => {
    await run(async () => {
      await api('/logout', { method: 'POST' })

      setMe(null)
      setPage('public')
      setMessage('Logged out.')
    })
  }

  // =====================================================
  // IMMEDIATE RECEIPT UPLOAD AND VERIFICATION
  // =====================================================
  const upload = async e => {
    e.preventDefault()

    setUploadResult('')

    await run(async () => {
      const fd = new FormData()

      fd.append('amount', receipt.amount)
      fd.append('reference', receipt.reference)
      fd.append('receipt', receipt.file)

      // Send receipt to backend.
      const result = await api('/receipts', {
        method: 'POST',
        body: fd
      })

      // Read the final decision returned by PHP immediately.
      if (result.status === 'verified') {
        setUploadResult('✓ تم التحقق بنجاح')
      } else if (result.status === 'rejected') {
        setUploadResult('✕ فشل التحقق')
      } else {
        throw new Error('Unexpected verification response.')
      }

      // Clear the upload form.
      setReceipt({
        amount: '',
        reference: '',
        file: null
      })

      // Refresh receipt lists and public transactions.
      await refresh()
    })
  }

  // Add admin transaction.
  const addTx = async e => {
    e.preventDefault()

    await run(async () => {
      await api('/admin/transactions', json('POST', tx))

      setMessage('Transaction entered.')

      setTx({
        ...tx,
        external_id: '',
        reference: '',
        amount: ''
      })

      await refresh()
    })
  }

  // Admin manual decision for old pending receipts.
  const decide = (id, decision) => run(async () => {
    await api(
      `/admin/receipts/${id}/decision`,
      json('POST', { decision })
    )

    setMessage('Decision saved.')
    await refresh()
  })

  return (
    <div className="shell">

      <header>
        <div>
          <div className="nav-bar-brand">
            <img
              src="/logo.png"
              alt="Logo"
              style={{ width: '100px' }}
            />
          </div>

          <div>
            <b>Vodafone Cash Verification</b>
            <small>Central payment dashboard</small>
          </div>
        </div>

        <nav>
          <button
            className={page === 'public' ? 'active' : ''}
            onClick={() => setPage('public')}
          >
            Public
          </button>

          {me && (
            <button onClick={() => setPage('upload')}>
              Upload receipt
            </button>
          )}

          {me && (
            <button onClick={() => setPage('mine')}>
              My receipts
            </button>
          )}

          {me?.role === 'admin' && (
            <button onClick={() => setPage('admin')}>
              Admin
            </button>
          )}

          {!me && (
            <button onClick={() => setPage('login')}>
              Login
            </button>
          )}

          {!me && (
            <button
              className="primary"
              onClick={() => setPage('register')}
            >
              Register
            </button>
          )}

          {me && (
            <button onClick={logout}>
              Logout · {me.username}
            </button>
          )}
        </nav>
      </header>

      <main>

        {message && <div className="notice">{message}</div>}
        {error && <div className="error">{error}</div>}

        {/* PUBLIC PAGE */}
        {page === 'public' && (
          <>
            <section className="hero">
              <span className="eyebrow">
                PUBLIC TRANSACTION FEED
              </span>

              <h1>
                Verified payments.
                <br />
                <em>Nothing else.</em>
              </h1>

              <p>
                Verified receipts, their uploaded images,
                and matched transaction details.
              </p>
            </section>

            <section className="panel">
              <div className="panelhead">
                <div>
                  <h2>Verified transactions</h2>
                  <p>Latest confirmed receipts</p>
                </div>

                <span className="pill green">
                  ● Verified only
                </span>
              </div>

              {publicRows.length === 0 ? (
                <p className="empty">
                  No verified transactions yet.
                </p>
              ) : (
                publicRows.map(r => (
                  <article
                    key={r.id}
                    style={{
                      padding: '22px 0',
                      borderBottom: '1px solid #e5e7eb'
                    }}
                  >
                    <div className="transaction">
                      <div>
                        <b>
                          Receipt #{r.id} · {Number(r.amount).toFixed(2)} EGP
                        </b>

                        <small>
                          Submitted reference: {r.reference_code} · {r.date}
                        </small>
                      </div>

                      <span className="pill green">
                        Verified
                      </span>
                    </div>

                    <PublicReceiptImage id={r.id} />

                    <PublicTransactionDetails receipt={r} />
                  </article>
                ))
              )}
            </section>
          </>
        )}

        {/* LOGIN AND REGISTER */}
        {(page === 'login' || page === 'register') && (
          <section className="formpanel">
            <span className="eyebrow">ACCOUNT</span>

            <h1>
              {page === 'login' ? 'Welcome back' : 'Create account'}
            </h1>

            <form onSubmit={page === 'login' ? login : register}>
              <label>
                Username

                <input
                  required
                  minLength="3"
                  maxLength="60"
                  value={auth.username}
                  onChange={e =>
                    setAuth({ ...auth, username: e.target.value })
                  }
                />
              </label>

              <label>
                Password

                <input
                  required
                  type="password"
                  minLength="10"
                  value={auth.password}
                  onChange={e =>
                    setAuth({ ...auth, password: e.target.value })
                  }
                />
              </label>

              <button
                className="primary full"
                disabled={busy}
              >
                {page === 'login' ? 'Login' : 'Create account'}
              </button>
            </form>

            <p
              className="switch"
              onClick={() =>
                setPage(page === 'login' ? 'register' : 'login')
              }
            >
              {page === 'login'
                ? 'Need an account? Register'
                : 'Already registered? Login'}
            </p>
          </section>
        )}

        {/* UPLOAD PAGE */}
        {page === 'upload' && (
          <section className="formpanel">
            <span className="eyebrow">
              PAYMENT SUBMISSION
            </span>

            <h1>Upload receipt</h1>

            <p>
              Enter the amount and transaction reference exactly
              as shown on the receipt. The system checks your
              payment immediately after submission.
            </p>

            <form onSubmit={upload}>
              <label>
                Amount (EGP)

                <input
                  type="number"
                  min="0.01"
                  step="0.01"
                  required
                  value={receipt.amount}
                  onChange={e =>
                    setReceipt({
                      ...receipt,
                      amount: e.target.value
                    })
                  }
                />
              </label>

              <label>
                Transaction reference

                <input
                  required
                  value={receipt.reference}
                  onChange={e =>
                    setReceipt({
                      ...receipt,
                      reference: e.target.value
                    })
                  }
                />
              </label>

              <label>
                Receipt image

                <input
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  required
                  onChange={e =>
                    setReceipt({
                      ...receipt,
                      file: e.target.files[0] || null
                    })
                  }
                />

                <small>
                  JPG, PNG or WEBP · Maximum 5 MB
                </small>
              </label>

              <button
                className="primary full"
                disabled={busy || !receipt.file}
              >
                {busy ? 'Checking payment...' : 'Submit receipt'}
              </button>
            </form>

            {uploadResult && (
              <div
                className={
                  uploadResult.startsWith('✓')
                    ? 'notice'
                    : 'error'
                }
                style={{ marginTop: 16 }}
              >
                {uploadResult}
              </div>
            )}
          </section>
        )}

        {/* MY RECEIPTS */}
        {page === 'mine' && (
          <section className="panel">
            <h2>My submissions</h2>

            {mine.length === 0 ? (
              <p className="empty">
                You have not uploaded any receipts.
              </p>
            ) : (
              mine.map(r => (
                <article
                  key={r.id}
                  style={{
                    padding: '18px 0',
                    borderBottom: '1px solid #e5e7eb'
                  }}
                >
                  <div className="transaction">
                    <div>
                      <b>
                        Receipt #{r.id} · {Number(r.amount).toFixed(2)} EGP
                      </b>

                      <small>
                        Submitted {r.created_at} · Reference: {r.reference_code}
                      </small>
                    </div>

                    <span
                      className={`pill ${
                        r.status === 'verified'
                          ? 'green'
                          : r.status === 'rejected'
                            ? 'red'
                            : 'yellow'
                      }`}
                    >
                      {r.status === 'verified'
                        ? 'Verified'
                        : r.status === 'rejected'
                          ? 'Rejected'
                          : r.status}
                    </span>
                  </div>

                  <ReceiptImage id={r.id} />

                  <TransactionDetails receipt={r} />
                </article>
              ))
            )}
          </section>
        )}

        {/* ADMIN PAGE */}
        {page === 'admin' && me?.role === 'admin' && (
          <>
            <section className="formpanel wide">
              <span className="eyebrow">
                ADMIN · TEST / TRUSTED RECORD ENTRY
              </span>

              <h2>Add incoming transaction</h2>

              <p>
                Prototype only: enter a transaction after
                independently confirming it. This form does not read SMS.
              </p>

              <form onSubmit={addTx} className="two">
                <label>
                  Unique source transaction ID

                  <input
                    required
                    value={tx.external_id}
                    onChange={e =>
                      setTx({ ...tx, external_id: e.target.value })
                    }
                  />
                </label>

                <label>
                  Receipt reference

                  <input
                    required
                    value={tx.reference}
                    onChange={e =>
                      setTx({ ...tx, reference: e.target.value })
                    }
                  />
                </label>

                <label>
                  Amount (EGP)

                  <input
                    type="number"
                    min="0.01"
                    step="0.01"
                    required
                    value={tx.amount}
                    onChange={e =>
                      setTx({ ...tx, amount: e.target.value })
                    }
                  />
                </label>

                <label>
                  Received at

                  <input
                    type="datetime-local"
                    required
                    value={tx.received_at}
                    onChange={e =>
                      setTx({ ...tx, received_at: e.target.value })
                    }
                  />
                </label>

                <button className="primary" disabled={busy}>
                  Add transaction record
                </button>
              </form>
            </section>

            <section className="panel">
              <h2>All receipt submissions</h2>

              {pending.length === 0 ? (
                <p className="empty">
                  No receipts have been submitted.
                </p>
              ) : (
                pending.map(r => (
                  <article
                    key={r.id}
                    style={{
                      padding: '20px 0',
                      borderBottom: '1px solid #e5e7eb'
                    }}
                  >
                    <div className="review">
                      <div>
                        <b>
                          Receipt #{r.id} · {Number(r.amount).toFixed(2)} EGP
                        </b>

                        <small>
                          User: {r.username} · Submitted reference: {r.reference_code} · {r.created_at}
                        </small>
                      </div>

                      <span
                        className={`pill ${
                          r.status === 'verified'
                            ? 'green'
                            : r.status === 'rejected'
                              ? 'red'
                              : 'yellow'
                        }`}
                      >
                        {r.status}
                      </span>
                    </div>

                    <ReceiptImage id={r.id} />

                    <TransactionDetails receipt={r} />

                    {r.status === 'pending' && (
                      <div
                        className="actions"
                        style={{ marginTop: 12 }}
                      >
                        <button
                          disabled={busy}
                          onClick={() => decide(r.id, 'verified')}
                        >
                          Verify match
                        </button>

                        <button
                          className="danger"
                          disabled={busy}
                          onClick={() => decide(r.id, 'rejected')}
                        >
                          Reject
                        </button>
                      </div>
                    )}
                  </article>
                ))
              )}
            </section>

            <section className="panel">
              <h2>Recorded transactions</h2>

              {transactions.map(t => (
                <div className="transaction" key={t.id}>
                  <div>
                    <b>
                      {Number(t.amount).toFixed(2)} EGP · {t.reference_code}
                    </b>

                    <small>
                      {t.external_id} · {t.received_at}
                    </small>
                  </div>

                  <span className="pill">
                    Recorded
                  </span>
                </div>
              ))}
            </section>
          </>
        )}

      </main>

      <footer>By Fares</footer>
    </div>
  )
}

