import { useEffect, useState } from 'react';

/**
 * True while the CSS media query matches. Falls back to `false` where `matchMedia` is missing
 * (server render, jsdom tests), so components keep their desktop markup there.
 */
export function useMediaQuery(query: string): boolean {
  const get = () => typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(query).matches;
  const [matches, setMatches] = useState(get);

  useEffect(() => {
    if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return undefined;
    const mq = window.matchMedia(query);
    const onChange = () => setMatches(mq.matches);
    onChange();
    mq.addEventListener?.('change', onChange);
    return () => mq.removeEventListener?.('change', onChange);
  }, [query]);

  return matches;
}

/** Phones and tablets (below Tailwind's `lg`, 1024 px): where the panels use cards instead of wide tables. */
export const useIsCompact = () => useMediaQuery('(max-width: 1023.98px)');
