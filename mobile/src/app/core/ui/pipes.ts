import { Pipe, PipeTransform } from '@angular/core';

const NGN = new Intl.NumberFormat('en-NG', { style: 'currency', currency: 'NGN', minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** Display only — amounts come from the API exactly as calculated by the server. */
@Pipe({ name: 'naira' })
export class NairaPipe implements PipeTransform {
  transform(v: number | string | null | undefined): string {
    if (v === null || v === undefined || v === '') {
      return '—';
    }
    return NGN.format(Number(v)).replace('NGN', '₦').replace(/\s/g, ' ');
  }
}

/** ISO date-time → "3 Dec 2026, 14:05" in the member's time zone. */
@Pipe({ name: 'when' })
export class WhenPipe implements PipeTransform {
  private readonly fmt = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  transform(v: string | null | undefined): string {
    if (!v) {
      return '—';
    }
    const d = new Date(v);
    return isNaN(d.getTime()) ? v : this.fmt.format(d);
  }
}

/** ISO date-time → "3 Dec 2026". */
@Pipe({ name: 'day' })
export class DayPipe implements PipeTransform {
  private readonly fmt = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
  transform(v: string | null | undefined): string {
    if (!v) {
      return '—';
    }
    const d = new Date(v);
    return isNaN(d.getTime()) ? v : this.fmt.format(d);
  }
}

/** "COMPLETED_AND_REINSERTED" → "Completed and reinserted" (display only). */
export function humanize(v: string | null | undefined): string {
  if (!v) {
    return '—';
  }
  const s = v.replace(/_/g, ' ').toLowerCase();
  return s.charAt(0).toUpperCase() + s.slice(1);
}

@Pipe({ name: 'humanize' })
export class HumanizePipe implements PipeTransform {
  transform(v: string | null | undefined): string {
    return humanize(v);
  }
}

/** Initials for an avatar: "Adaobi Okonkwo" → "AO". */
export function initials(name: string | null | undefined): string {
  const parts = (name ?? '').trim().split(/\s+/).filter(Boolean);
  return ((parts[0]?.[0] ?? '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() || '?';
}
