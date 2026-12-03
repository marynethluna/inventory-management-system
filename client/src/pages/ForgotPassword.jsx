import { useEffect, useState } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import { ArrowLeft, CheckCircle2, KeyRound, Mail, RefreshCw, Send, ShieldAlert } from 'lucide-react';
import api from '../api/client';
import { useToast } from '../context/ToastContext';
import { useAuth } from '../context/AuthContext';
import { AuthFooter, AuthLayout } from '../components/AuthLayout';
import { PasswordStrength, passwordIssues } from '../components/PasswordRules';

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export default function ForgotPassword() {
  const location = useLocation();
  const toast = useToast();
  const { logout } = useAuth();
  const [searchParams] = useSearchParams();
  const token = searchParams.get('token') || '';
  const [linkToken, setLinkToken] = useState(token);
  const [login, setLogin] = useState(() => {
    const enteredEmail = location.state?.email;
    return typeof enteredEmail === 'string' && EMAIL_RE.test(enteredEmail.trim()) ? enteredEmail.trim() : '';
  });
  const [step, setStep] = useState(token ? 3 : 1);
  const [code, setCode] = useState('');
  const [sentTo, setSentTo] = useState('');
  const [demoCode, setDemoCode] = useState('');
  const [resendSeconds, setResendSeconds] = useState(0);
  const [form, setForm] = useState({ password: '', confirmPassword: '' });
  const [passwordFocused, setPasswordFocused] = useState(false);
  const [errors, setErrors] = useState({});
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);
  const [completed, setCompleted] = useState(false);

  useEffect(() => {
    if (!token) return undefined;

    let isMounted = true;
    setLoading(true);
    api.post('/auth/reset/verify', { token })
      .then(() => {
        if (isMounted) {
          setError('');
          setStep(3);
        }
      })
      .catch(() => {
        if (isMounted) {
          setLinkToken('');
          setStep(1);
          setError('Link expired or has already been used. Request a new reset code.');
        }
      })
      .finally(() => {
        if (isMounted) setLoading(false);
      });

    return () => {
      isMounted = false;
    };
  }, [token]);

  useEffect(() => {
    if (resendSeconds <= 0) return undefined;

    const timer = window.setInterval(() => {
      setResendSeconds((seconds) => Math.max(0, seconds - 1));
    }, 1000);

    return () => window.clearInterval(timer);
  }, [resendSeconds > 0]);

  const sendCode = async (event) => {
    event.preventDefault();
    setError('');
    if (!EMAIL_RE.test(login.trim())) {
      setError('Enter the email address registered on your account.');
      return;
    }

    setLoading(true);
    try {
      const response = await api.post('/auth/forgot', { login: login.trim().toLowerCase() });
      setSentTo(response.sent_to || '');
      setDemoCode(response.demo_code || '');
      setCode('');
      setStep(2);
      setResendSeconds(response.resend_after || 60);
    } catch (requestError) {
      setError(requestError.message || 'Unable to send a reset code. Please try again.');
    } finally {
      setLoading(false);
    }
  };

  const verifyCode = async (event) => {
    event.preventDefault();
    setError('');
    if (!/^\d{6}$/.test(code)) {
      setError('Enter the 6-digit code from your email.');
      return;
    }

    setLoading(true);
    try {
      await api.post('/auth/reset/verify', { login: login.trim().toLowerCase(), code });
      setStep(3);
    } catch (requestError) {
      setError(requestError.message || 'Unable to verify that code.');
      if (requestError.status === 410 || (requestError.status === 429 && requestError.message.includes('wrong codes'))) {
        setStep(1);
        setCode('');
      }
    } finally {
      setLoading(false);
    }
  };

  const resetPassword = async (event) => {
    event.preventDefault();
    setError('');

    const nextErrors = {};
    if (passwordIssues(form.password).length) {
      nextErrors.password = 'Password must meet all listed requirements.';
    }
    if (form.confirmPassword !== form.password) {
      nextErrors.confirmPassword = 'The passwords do not match.';
    }
    setErrors(nextErrors);
    if (Object.keys(nextErrors).length > 0) return;

    setLoading(true);
    try {
      const body = linkToken
        ? { token: linkToken, password: form.password, confirm_password: form.confirmPassword }
        : {
          login: login.trim().toLowerCase(),
          code,
          password: form.password,
          confirm_password: form.confirmPassword,
        };
      const response = await api.post('/auth/reset', body);
      setCompleted(true);
      toast.success(response.message);
      window.setTimeout(() => logout(), 1600);
    } catch (requestError) {
      setError(requestError.message || 'Unable to reset your password.');
      const responseErrors = requestError.details;
      if (Array.isArray(responseErrors)) {
        const fieldErrors = {};
        responseErrors.forEach((detail) => {
          fieldErrors[detail.field] = detail.message;
        });
        setErrors(fieldErrors);
      } else if (responseErrors && typeof responseErrors === 'object') {
        const fieldErrors = {};
        Object.entries(responseErrors).forEach(([field, messages]) => {
          fieldErrors[field === 'confirm_password' ? 'confirmPassword' : field] = Array.isArray(messages)
            ? messages[0]
            : messages;
        });
        setErrors(fieldErrors);
      }

      if (requestError.status === 410 || (requestError.status === 429 && requestError.message.includes('wrong codes'))) {
        setLinkToken('');
        setStep(1);
      }
    } finally {
      setLoading(false);
    }
  };

  const startOver = () => {
    setStep(1);
    setLinkToken('');
    setCode('');
    setForm({ password: '', confirmPassword: '' });
    setErrors({});
    setError('');
    setResendSeconds(0);
  };

  if (loading && token && step === 3 && !completed) {
    return (
      <AuthLayout>
        <h2>Checking reset link</h2>
        <p className="sub">Please wait while we verify your one-time link.</p>
        <div className="login-note" role="status"><span className="spinner" /> Verifying link…</div>
        <AuthFooter />
      </AuthLayout>
    );
  }

  if (completed) {
    return (
      <AuthLayout>
        <div className="auth-done" role="status">
          <span className="auth-done-icon"><CheckCircle2 size={22} /></span>
          <h3>Password reset</h3>
          <p className="sub">Your password has been reset. Log in with your new password.</p>
          <p className="field-hint">You have been signed out on all devices.</p>
        </div>
        <AuthFooter />
      </AuthLayout>
    );
  }

  return (
    <AuthLayout>
      <h2>Forgot password</h2>
      <p className="sub">
        {step === 1 && 'We’ll help you securely reset your account password.'}
        {step === 2 && 'Enter the 6-digit code sent to your email address.'}
        {step === 3 && 'Choose a new password for your account.'}
      </p>

      <ol className="reset-steps" aria-label="Password reset steps">
        {['Find account', 'Enter code', 'New password'].map((label, index) => (
          <li key={label} className={step >= index + 1 ? 'is-current' : ''}>
            <span>{index + 1}</span>{label}
          </li>
        ))}
      </ol>

      {step === 1 && (
        <form className="login-form" onSubmit={sendCode} noValidate>
          <div className="field">
            <label htmlFor="login">Email address</label>
            <div className="input-icon-wrap">
              <Mail size={15} />
              <input
                id="login"
                type="email"
                className={`input ${error ? 'invalid' : ''}`}
                autoComplete="email"
                placeholder="name@school.edu"
                value={login}
                onChange={(event) => {
                  setLogin(event.target.value);
                  if (error) setError('');
                }}
                autoFocus={!token}
                maxLength={120}
              />
            </div>
            {error && <span className="field-error">{error}</span>}
          </div>
          <button type="submit" className="btn btn-primary btn-block" disabled={loading} style={{ minHeight: 40 }}>
            {loading ? <span className="spinner" /> : <Send size={15} />}
            {loading ? 'Sending code…' : 'Send reset code'}
          </button>
        </form>
      )}

      {step === 2 && (
        <form className="login-form" onSubmit={verifyCode} noValidate>
          <div className="reset-destination" role="status">
            If an account matches, the code and reset link were sent to <strong>{sentTo}</strong>.
          </div>
          {demoCode && (
            <div className="reset-demo-code" role="status">
              <span>Demo code</span>
              <strong>{demoCode}</strong>
            </div>
          )}
          <div className="field">
            <label htmlFor="code">6-digit code</label>
            <div className="input-icon-wrap">
              <KeyRound size={15} />
              <input
                id="code"
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                className={`input ${error ? 'invalid' : ''}`}
                placeholder="000000"
                value={code}
                onChange={(event) => {
                  setCode(event.target.value.replace(/\D/g, '').slice(0, 6));
                  if (error) setError('');
                }}
                autoFocus
                maxLength={6}
              />
            </div>
            {error && <span className="field-error">{error}</span>}
          </div>
          <button type="submit" className="btn btn-primary btn-block" disabled={loading} style={{ minHeight: 40 }}>
            {loading ? <span className="spinner" /> : <CheckCircle2 size={15} />}
            {loading ? 'Verifying code…' : 'Verify code'}
          </button>
          <button
            type="button"
            className="btn btn-secondary btn-block"
            onClick={sendCode}
            disabled={loading || resendSeconds > 0}
          >
            <RefreshCw size={14} />
            {resendSeconds > 0 ? `Resend code in ${resendSeconds}s` : 'Resend code'}
          </button>
          <p className="field-hint">The code expires in 15 minutes. Check your spam folder if it is not in your inbox.</p>
        </form>
      )}

      {step === 3 && (
        <form className="login-form" onSubmit={resetPassword} noValidate>
          <div className="login-note">
            <ShieldAlert size={15} />
            <span>Your password must be different from your current password. You’ll be signed out on all devices.</span>
          </div>
          <div className="field">
            <label htmlFor="password">New password</label>
            <input
              id="password"
              type="password"
              autoComplete="new-password"
              className={`input ${errors.password ? 'invalid' : ''}`}
              placeholder="Enter a new password"
              value={form.password}
              onChange={(event) => {
                setForm((current) => ({ ...current, password: event.target.value }));
                setErrors((current) => ({ ...current, password: undefined }));
              }}
              onFocus={() => setPasswordFocused(true)}
              onBlur={() => setPasswordFocused(false)}
              autoFocus
              maxLength={72}
            />
            {errors.password && <span className="field-error">{errors.password}</span>}
            <PasswordStrength value={form.password} isVisible={passwordFocused || form.password.length > 0} />
          </div>
          <div className="field">
            <label htmlFor="confirm-password">Confirm new password</label>
            <input
              id="confirm-password"
              type="password"
              autoComplete="new-password"
              className={`input ${errors.confirmPassword ? 'invalid' : ''}`}
              placeholder="Re-enter the new password"
              value={form.confirmPassword}
              onChange={(event) => {
                setForm((current) => ({ ...current, confirmPassword: event.target.value }));
                setErrors((current) => ({ ...current, confirmPassword: undefined }));
              }}
              maxLength={72}
            />
            {errors.confirmPassword && <span className="field-error">{errors.confirmPassword}</span>}
          </div>
          {error && <div className="login-error" role="alert"><ShieldAlert size={14} /><span>{error}</span></div>}
          <button type="submit" className="btn btn-primary btn-block" disabled={loading} style={{ minHeight: 40 }}>
            {loading ? <span className="spinner" /> : <KeyRound size={15} />}
            {loading ? 'Updating password…' : 'Reset password'}
          </button>
        </form>
      )}

      <div className="auth-switch">
        {step === 2 ? (
          <button type="button" className="btn-text" onClick={startOver}>← Use a different account</button>
        ) : (
          <Link to="/login">
            <ArrowLeft size={11} style={{ display: 'inline', verticalAlign: '-1px' }} /> Back to sign in
          </Link>
        )}
      </div>

      <AuthFooter />
    </AuthLayout>
  );
}
