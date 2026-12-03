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

/** ISO date-time → "3 Dec 2026, 14:05" in the operator's locale/time zone. */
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
