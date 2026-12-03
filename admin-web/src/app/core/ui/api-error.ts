import { HttpErrorResponse } from '@angular/common/http';
import { Observable, firstValueFrom } from 'rxjs';

export interface ApiFailure {
  status: number;
  code: string;
  message: string;
  /** field → messages, from the 422 `details` object (Interaction States §7.3: map details to fields). */
  fields: Record<string, string[]>;
  network: boolean;
}

export function apiFailure(err: unknown): ApiFailure {
  if (err instanceof HttpErrorResponse) {
    if (err.status === 0) {
      return { status: 0, code: 'NETWORK', message: 'Connection lost — check your network and retry.', fields: {}, network: true };
    }
    const e = err.error?.error;
    const fields: Record<string, string[]> = {};
    if (e?.details && typeof e.details === 'object' && !Array.isArray(e.details)) {
      for (const [k, v] of Object.entries(e.details as Record<string, unknown>)) {
        fields[k] = Array.isArray(v) ? v.map(String) : [String(v)];
      }
    }
    return { status: err.status, code: e?.code ?? `HTTP_${err.status}`, message: e?.message ?? `Request failed (${err.status}).`, fields, network: false };
  }
  return { status: -1, code: 'UNKNOWN', message: 'Something went wrong. Please retry.', fields: {}, network: false };
}

/** All messages of a failure, field messages first (for a form-level summary). */
export function allMessages(f: ApiFailure): string[] {
  const list = Object.values(f.fields).flat();
  return list.length ? list : [f.message];
}

/** Await an API observable; failures are rethrown as { failure } for SwalService.confirm and forms. */
export async function call<T>(o: Observable<T>): Promise<T> {
  try {
    return await firstValueFrom(o);
  } catch (e) {
    throw { failure: apiFailure(e) };
  }
}
