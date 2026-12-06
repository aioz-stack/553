import { Link } from '@inertiajs/react';
import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode, SelectHTMLAttributes, TextareaHTMLAttributes } from 'react';

/*
 * Small TypeScript UI kit that reuses Baseplate's exact Tailwind classes
 * (cards, inputs, buttons, badges, metric cards) so new pages match the
 * template's design system.
 */

const cx = (...classes: Array<string | false | null | undefined>) => classes.filter(Boolean).join(' ');

export function Card({ title, subtitle, actions, children, className }: { title?: ReactNode; subtitle?: ReactNode; actions?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <div className={cx('min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs sm:p-5 dark:border-gray-800 dark:bg-white/[0.03] lg:p-6', className)}>
      {(title || actions) && (
        <div className="mb-4 flex flex-col gap-3 sm:mb-6 sm:flex-row sm:items-center sm:justify-between">
          <div className="min-w-0">
            {title && <h3 className="text-base font-semibold text-gray-800 sm:text-lg dark:text-white/90">{title}</h3>}
            {subtitle && <p className="text-sm text-gray-500 dark:text-gray-400">{subtitle}</p>}
          </div>
          {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
      )}
      {children}
    </div>
  );
}

type Variant = 'primary' | 'outline' | 'danger' | 'ghost' | 'success';

const variants: Record<Variant, string> = {
  primary: 'bg-brand-500 text-white hover:bg-brand-600',
  outline: 'border border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/[0.03]',
  danger: 'border border-red-500 text-red-500 hover:bg-red-50 dark:hover:bg-red-500/10',
  ghost: 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/5',
  success: 'bg-success-500 text-white hover:bg-success-600',
};

export function Button({ variant = 'primary', size = 'md', className, ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: Variant; size?: 'sm' | 'md' }) {
  return (
    <button
      {...props}
      className={cx(
        'inline-flex items-center justify-center gap-2 rounded-lg font-medium transition focus-visible:outline-none focus-visible:ring-3 focus-visible:ring-brand-500/20 active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-60 disabled:active:scale-100',
        size === 'sm' ? 'px-3 py-2 text-sm' : 'px-4 py-2.5 text-sm',
        variants[variant],
        className,
      )}
    />
  );
}

export function LinkButton({ href, variant = 'primary', children, className }: { href: string; variant?: Variant; children: ReactNode; className?: string }) {
  return (
    <Link href={href} className={cx('inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium transition', variants[variant], className)}>
      {children}
    </Link>
  );
}

const inputClass =
  'dark:bg-dark-900 shadow-theme-xs focus:border-brand-300 focus:ring-brand-500/10 h-11 w-full rounded-lg border border-gray-300 bg-transparent px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-hidden focus:ring-3 dark:border-gray-700 dark:bg-gray-900 dark:text-white/90 dark:placeholder:text-white/30 dark:focus:border-brand-800';

export function Field({ label, error, hint, children, required }: { label: string; error?: string; hint?: ReactNode; children: ReactNode; required?: boolean }) {
  return (
    <div>
      <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-400">
        {label}
        {required && <span className="text-error-500">*</span>}
      </label>
      {children}
      {hint && !error && <p className="mt-1.5 text-xs text-gray-500 dark:text-gray-400">{hint}</p>}
      {error && <p className="mt-1.5 text-xs text-error-500">{error}</p>}
    </div>
  );
}

export function Input(props: InputHTMLAttributes<HTMLInputElement>) {
  return <input {...props} className={cx(inputClass, props.className)} />;
}

export function Select({ children, ...props }: SelectHTMLAttributes<HTMLSelectElement>) {
  return (
    <select {...props} className={cx(inputClass, 'appearance-none pr-10', props.className)}>
      {children}
    </select>
  );
}

export function Textarea(props: TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea {...props} className={cx(inputClass, 'h-auto min-h-24', props.className)} />;
}

const badgeTones = {
  gray: 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-white/80',
  brand: 'bg-brand-50 text-brand-500 dark:bg-brand-500/15 dark:text-brand-400',
  success: 'bg-success-50 text-success-600 dark:bg-success-500/15 dark:text-success-500',
  error: 'bg-error-50 text-error-600 dark:bg-error-500/15 dark:text-error-500',
  warning: 'bg-warning-50 text-warning-600 dark:bg-warning-500/15 dark:text-orange-400',
};

export type Tone = keyof typeof badgeTones;

export function Badge({ tone = 'gray', children }: { tone?: Tone; children: ReactNode }) {
  return <span className={cx('inline-flex items-center rounded-full px-2.5 py-0.5 text-theme-xs font-medium', badgeTones[tone])}>{children}</span>;
}

export function statusTone(status: string | null | undefined): Tone {
  const s = (status ?? '').toLowerCase();

  if (['active', 'completed', 'paid', 'settled', 'approved', 'in', 'ready', 'connected'].includes(s)) {
    return 'success';
  }

  if (['cancelled', 'suspended', 'rejected', 'failed', 'reversed', 'out', 'closed'].includes(s)) {
    return 'error';
  }

  if (['pending', 'arranging', 'waiting_for_players', 'scoring', 'maintenance', 'in_game'].includes(s)) {
    return 'warning';
  }

  return 'brand';
}

/**
 * Same look as Baseplate's MetricCard.
 */
export function StatCard({ label, value, hint, icon }: { label: string; value: ReactNode; hint?: ReactNode; icon?: ReactNode }) {
  return (
    <div className="min-w-0 rounded-2xl border border-gray-200 bg-white p-4 shadow-theme-xs sm:p-5 dark:border-gray-800 dark:bg-white/[0.03] md:p-6">
      {icon && <div className="mb-4 flex h-11 w-11 items-center justify-center rounded-xl bg-gray-100 fill-gray-800 sm:mb-5 sm:h-12 sm:w-12 dark:bg-gray-800 dark:fill-white/90">{icon}</div>}
      <span className="text-xs text-gray-500 sm:text-sm dark:text-gray-400">{label}</span>
      <h4 className="mt-1.5 truncate text-xl font-bold tabular-nums text-gray-800 sm:mt-2 sm:text-title-sm dark:text-white/90">{value}</h4>
      {hint && <p className="mt-1 text-theme-xs text-gray-500 dark:text-gray-400">{hint}</p>}
    </div>
  );
}

export function Alert({ tone = 'error', children }: { tone?: 'error' | 'success' | 'warning' | 'info'; children: ReactNode }) {
  const tones = {
    error: 'border-red-200 bg-red-50 text-red-700 dark:border-red-900/40 dark:bg-red-900/20 dark:text-red-300',
    success: 'border-green-200 bg-green-50 text-green-700 dark:border-green-900/40 dark:bg-green-900/20 dark:text-green-300',
    warning: 'border-warning-200 bg-warning-50 text-warning-700 dark:border-warning-900/40 dark:bg-warning-900/20 dark:text-warning-300',
    info: 'border-brand-200 bg-brand-50 text-brand-700 dark:border-brand-900/40 dark:bg-brand-900/20 dark:text-brand-300',
  };

  return <div className={cx('mb-4 rounded-lg border px-4 py-3 text-sm', tones[tone])}>{children}</div>;
}

export function Spinner() {
  return <div className="mx-auto h-8 w-8 animate-spin rounded-full border-4 border-solid border-brand-500 border-t-transparent" />;
}

export function Empty({ children }: { children: ReactNode }) {
  return <p className="py-8 text-center text-sm text-gray-500 dark:text-gray-400">{children}</p>;
}

export function Tabs<T extends string>({ value, options, onChange }: { value: T; options: Array<{ value: T; label: string }>; onChange: (v: T) => void }) {
  return (
    <div className="no-scrollbar flex max-w-full items-center gap-0.5 overflow-x-auto rounded-lg bg-gray-100 p-0.5 dark:bg-gray-900 [&>button]:shrink-0 [&>button]:whitespace-nowrap">
      {options.map((option) => (
        <button
          key={option.value}
          onClick={() => onChange(option.value)}
          className={cx(
            'rounded-md px-3 py-2 text-theme-sm font-medium',
            value === option.value ? 'shadow-theme-xs bg-white text-gray-900 dark:bg-gray-800 dark:text-white' : 'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white',
          )}
        >
          {option.label}
        </button>
      ))}
    </div>
  );
}

export function Modal({ open, title, onClose, children }: { open: boolean; title: string; onClose: () => void; children: ReactNode }) {
  if (!open) {
    return null;
  }

  return (
    <div className="fixed inset-0 z-999999 flex items-end justify-center bg-gray-900/50 backdrop-blur-sm sm:items-center sm:p-4" onClick={onClose}>
      <div role="dialog" aria-modal="true" aria-label={title} className="shadow-theme-xl max-h-[92dvh] w-full overflow-y-auto overscroll-contain rounded-t-3xl border border-gray-200 bg-white px-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] pt-3 sm:max-h-[90vh] sm:max-w-2xl sm:rounded-2xl sm:p-6 dark:border-gray-800 dark:bg-gray-900" onClick={(e) => e.stopPropagation()}>
        <span aria-hidden className="mx-auto mb-3 block h-1.5 w-10 rounded-full bg-gray-200 sm:hidden dark:bg-gray-700" />
        <div className="mb-5 flex items-center justify-between gap-3">
          <h3 className="min-w-0 text-lg font-semibold text-gray-800 dark:text-white/90">{title}</h3>
          <button onClick={onClose} className="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-white/5 dark:hover:text-white" aria-label="Close">
            ✕
          </button>
        </div>
        {children}
      </div>
    </div>
  );
}
