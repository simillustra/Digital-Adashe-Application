import { DestroyRef, inject, signal } from '@angular/core';
import { Observable, Subscription } from 'rxjs';
import type { PageMeta } from '../api/types';
import { ApiFailure, apiFailure } from './api-error';

/**
 * Loading / refreshing / error / data state for one API read (Interaction States §7.1):
 * first load → skeleton (`loading`); later reloads keep the data and show `refreshing` (overlay + top bar).
 * A newer load cancels an older one, so a slow response never overwrites a newer filter.
 */
export class Resource<T> {
  readonly data = signal<T | null>(null);
  readonly loading = signal(false);
  readonly refreshing = signal(false);
  readonly error = signal<ApiFailure | null>(null);
  private sub: Subscription | null = null;

  constructor(private readonly fetch: () => Observable<T>) {
    inject(DestroyRef).onDestroy(() => this.sub?.unsubscribe());
  }

  load(): void {
    this.sub?.unsubscribe();
    const first = this.data() === null;
    this.loading.set(first);
    this.refreshing.set(!first);
    this.error.set(null);
    this.sub = this.fetch().subscribe({
      next: v => {
        this.data.set(v);
        this.loading.set(false);
        this.refreshing.set(false);
      },
      error: e => {
        this.error.set(apiFailure(e));
        this.loading.set(false);
        this.refreshing.set(false);
      },
    });
  }
}

export interface PagedData<T> { data: T[]; meta: PageMeta }
