import type { ReactNode } from 'react';
import { useIsCompact } from '../lib/useMediaQuery';
import { Empty, Spinner } from './ui';

export interface Column<T> {
  key: string;
  label: string;
  render: (row: T) => ReactNode;
  align?: 'left' | 'right';
}

const isActionColumn = (c: Column<unknown>) => c.label === '' || ['act', 'action', 'actions'].includes(c.key);

/**
 * Table markup and styling taken from Baseplate's Crud/Index page. Below `lg` each row is shown
 * as a card (label / value pairs, row buttons at the bottom) so phones never scroll sideways.
 */
export default function DataTable<T>({ columns, rows, loading, empty = 'Nothing to show yet.', rowKey }: { columns: Column<T>[]; rows: T[] | undefined; loading?: boolean; empty?: string; rowKey: (row: T) => string | number }) {
  const compact = useIsCompact();

  if (compact) {
    const fields = columns.filter((c) => !isActionColumn(c as Column<unknown>));
    const actions = columns.filter((c) => isActionColumn(c as Column<unknown>));
    return (
      <div>
        {loading && (
          <div className="py-8">
            <Spinner />
          </div>
        )}
        {!loading && (rows?.length ?? 0) === 0 && (
          <div className="rounded-2xl border border-dashed border-gray-200 dark:border-gray-800">
            <Empty>{empty}</Empty>
          </div>
        )}
        {!loading && (rows?.length ?? 0) > 0 && (
          <ul className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {rows?.map((row) => (
              <li key={rowKey(row)} className="rounded-2xl border border-gray-200 bg-white p-4 text-sm text-gray-700 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03] dark:text-gray-300">
                <dl className="grid grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-4 gap-y-2">
                  {fields.map((column) => (
                    <div key={column.key} className="contents">
                      <dt className="pt-0.5 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{column.label}</dt>
                      <dd className="min-w-0 break-words text-right [&_.truncate]:max-w-full [&_.whitespace-nowrap]:whitespace-normal">{column.render(row)}</dd>
                    </div>
                  ))}
                </dl>
                {actions.map((column) => (
                  <div key={column.key} className="mt-3 flex flex-wrap justify-end gap-2 border-t border-gray-100 pt-3 dark:border-gray-800">
                    {column.render(row)}
                  </div>
                ))}
              </li>
            ))}
          </ul>
        )}
      </div>
    );
  }

  return (
    <div className="overflow-hidden rounded-2xl border border-gray-200 dark:border-gray-800">
      <div className="overflow-x-auto">
        <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-800">
          <thead className="bg-gray-50 dark:bg-gray-900/40">
            <tr>
              {columns.map((column) => (
                <th key={column.key} className={`px-4 py-3 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 ${column.align === 'right' ? 'text-right' : 'text-left'}`}>
                  {column.label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-200 bg-white dark:divide-gray-800 dark:bg-transparent">
            {loading && (
              <tr>
                <td colSpan={columns.length} className="px-4 py-8">
                  <Spinner />
                </td>
              </tr>
            )}
            {!loading && (rows?.length ?? 0) === 0 && (
              <tr>
                <td colSpan={columns.length}>
                  <Empty>{empty}</Empty>
                </td>
              </tr>
            )}
            {!loading &&
              rows?.map((row) => (
                <tr key={rowKey(row)}>
                  {columns.map((column) => (
                    <td key={column.key} className={`whitespace-nowrap px-4 py-4 text-sm text-gray-700 dark:text-gray-300 ${column.align === 'right' ? 'text-right' : ''}`}>
                      {column.render(row)}
                    </td>
                  ))}
                </tr>
              ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

/**
 * Pager for Laravel API resource pagination (`meta.current_page/last_page`).
 */
export function Pager({ meta, onPage }: { meta?: { current_page: number; last_page: number; total: number }; onPage: (page: number) => void }) {
  if (!meta || meta.last_page <= 1) {
    return null;
  }

  const button = (page: number, label: ReactNode, disabled = false, active = false) => (
    <button
      key={`${label}-${page}`}
      disabled={disabled}
      onClick={() => onPage(page)}
      className={`rounded-lg border px-3 py-2 text-sm ${
        active
          ? 'border-brand-500 bg-brand-500 text-white'
          : disabled
            ? 'cursor-not-allowed border-gray-200 text-gray-400 dark:border-gray-800'
            : 'border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/[0.03]'
      }`}
    >
      {label}
    </button>
  );

  const start = Math.max(1, meta.current_page - 2);
  const end = Math.min(meta.last_page, start + 4);
  const pages = [];

  for (let p = start; p <= end; p++) {
    pages.push(button(p, p, false, p === meta.current_page));
  }

  return (
    <div className="mt-6 flex flex-wrap items-center gap-1.5">
      {button(meta.current_page - 1, '« Previous', meta.current_page <= 1)}
      {pages}
      {button(meta.current_page + 1, 'Next »', meta.current_page >= meta.last_page)}
      <span className="ml-2 text-sm text-gray-500 dark:text-gray-400">{meta.total} total</span>
    </div>
  );
}
