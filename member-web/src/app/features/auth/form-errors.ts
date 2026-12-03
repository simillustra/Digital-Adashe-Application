import { signal } from '@angular/core';
import { ApiFailure } from '../../core/ui/api-error';

/** Server validation errors (422 details) mapped to form fields — the server owns every rule. */
export class FormErrors {
  readonly failure = signal<ApiFailure | null>(null);

  field(name: string): string | null {
    return this.failure()?.fields[name]?.[0] ?? null;
  }

  /** Message for the top of the form when the error is not about one field. */
  general(): string | null {
    const f = this.failure();
    return f && Object.keys(f.fields).length === 0 ? f.message : null;
  }

  set(f: ApiFailure | null): void {
    this.failure.set(f);
  }
}
