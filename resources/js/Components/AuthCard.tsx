import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import GuestLayout from '../Layouts/GuestLayout';

/**
 * Guest page in the same split layout as Login (form column + brand panel on large screens),
 * used by Register, Forgot Password and Reset Password. On phones it is a single, full-height
 * column with the logo on top and comfortable touch targets.
 */
export default function AuthCard({ title, subtitle, children, footer }: { title: string; subtitle?: string; children: ReactNode; footer?: ReactNode }) {
  return (
    <GuestLayout>
      <Head title={title} />
      <div className="relative z-1 flex min-h-dvh flex-col bg-white lg:flex-row dark:bg-gray-900">
        <main className="flex flex-1 flex-col px-5 pb-10 pt-[calc(1.5rem+env(safe-area-inset-top))] sm:px-10 lg:px-14 xl:px-20">
          <Link href="/" className="inline-flex w-fit items-center" aria-label="Pusoy 13 home">
            <img className="dark:hidden" src="/images/logo/pusoy-logo.svg" alt="Pusoy 13" />
            <img className="hidden dark:block" src="/images/logo/pusoy-logo-dark.svg" alt="Pusoy 13" />
          </Link>
          <div className="flex flex-1 items-center justify-center py-8 sm:py-12">
            <div className="w-full max-w-[440px]">
              <p className="text-theme-xs font-semibold uppercase tracking-[0.2em] text-brand-500 dark:text-brand-400">Pusoy 13</p>
              <h1 className="mt-3 text-2xl font-semibold text-gray-800 sm:text-title-sm dark:text-white/90">{title}</h1>
              {subtitle && <p className="mt-2 text-sm leading-relaxed text-gray-500 dark:text-gray-400">{subtitle}</p>}
              <div className="mt-7">{children}</div>
              {footer && <div className="mt-6 text-sm text-gray-700 dark:text-gray-400">{footer}</div>}
            </div>
          </div>
        </main>

        <aside className="relative hidden overflow-hidden bg-brand-950 lg:flex lg:w-[44%]" aria-hidden="true">
          <div className="pointer-events-none absolute -left-32 top-1/4 size-96 rounded-full bg-brand-500/25 blur-[120px]" />
          <div className="pointer-events-none absolute -right-24 bottom-0 size-96 rounded-full bg-brand-700/30 blur-[120px]" />
          <span className="pointer-events-none absolute -right-8 top-20 select-none text-[11rem] leading-none text-white/[0.035]">♠</span>
          <span className="pointer-events-none absolute -left-6 bottom-24 select-none text-[9rem] leading-none text-white/[0.03]">♦</span>
          <div className="relative z-1 flex w-full flex-col justify-center p-10 xl:p-14">
            <p className="text-[11px] font-semibold uppercase tracking-[0.24em] text-brand-300">Four players · Thirteen cards</p>
            <h2 className="mt-4 max-w-md text-title-sm font-semibold leading-tight text-white">
              Three hands.
              <br />
              <span className="text-brand-300">One winner.</span>
            </h2>
            <p className="mt-4 max-w-sm text-sm leading-relaxed text-white/60">Every deal, reveal and score is decided on the server, so every table is fair.</p>
          </div>
        </aside>
      </div>
    </GuestLayout>
  );
}
