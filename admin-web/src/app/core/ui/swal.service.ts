import { Injectable } from '@angular/core';
import Swal, { SweetAlertIcon, SweetAlertOptions } from 'sweetalert2';
import { ApiFailure, allMessages } from './api-error';

/**
 * SweetAlert2 with the admin look (Interaction States §8): Bootstrap buttons ≥ 44 px, no heightAuto,
 * focus returns to the trigger, confirm shows a spinner and stays disabled while the request runs.
 */
@Injectable({ providedIn: 'root' })
export class SwalService {
  private readonly base: SweetAlertOptions = {
    heightAuto: false,
    buttonsStyling: false,
    reverseButtons: true,
    returnFocus: true,
    customClass: {
      popup: 'da-swal',
      confirmButton: 'btn btn-admin-primary btn-touch',
      cancelButton: 'btn btn-outline-secondary btn-touch',
      denyButton: 'btn btn-danger btn-touch',
      input: 'form-control',
      validationMessage: 'da-swal-validation',
    },
  };

  /**
   * Confirm, then run `action` with the dialog open (loading). Resolves to the action's result, or null if cancelled.
   * Errors from the action are shown inside the dialog (validation message) so the operator can fix and retry.
   */
  async confirm<T>(opts: { title: string; html?: string; confirmText: string; danger?: boolean; icon?: SweetAlertIcon;
    input?: { label: string; placeholder?: string; type?: 'text' | 'textarea'; required?: string; value?: string };
    action: (input: string) => Promise<T>; }): Promise<{ value: T; input: string } | null> {
    let input = '';
    const r = await Swal.fire({
      ...this.base,
      customClass: { ...(this.base.customClass as object), confirmButton: `btn ${opts.danger ? 'btn-danger' : 'btn-admin-primary'} btn-touch` },
      title: opts.title,
      html: opts.html,
      icon: opts.icon ?? (opts.danger ? 'warning' : 'question'),
      showCancelButton: true,
      confirmButtonText: opts.confirmText,
      cancelButtonText: 'Cancel',
      focusCancel: !!opts.danger,
      input: opts.input ? (opts.input.type ?? 'text') : undefined,
      inputLabel: opts.input?.label,
      inputPlaceholder: opts.input?.placeholder,
      inputValue: opts.input?.value ?? '',
      inputAttributes: opts.input ? { 'aria-label': opts.input.label, maxlength: '500' } : undefined,
      inputValidator: opts.input?.required ? (v: string) => (v.trim() === '' ? opts.input!.required! : null) : undefined,
      showLoaderOnConfirm: true,
      allowOutsideClick: () => !Swal.isLoading(),
      allowEscapeKey: () => !Swal.isLoading(),
      preConfirm: async (value: string) => {
        input = typeof value === 'string' ? value.trim() : '';
        try {
          return await opts.action(input);
        } catch (e) {
          const f = (e as { failure?: ApiFailure }).failure;
          Swal.showValidationMessage(f ? allMessages(f).join(' ') : 'Request failed. Please retry.');
          return false;
        }
      },
    });
    return r.isConfirmed ? { value: r.value as T, input } : null;
  }

  success(title: string, html?: string): Promise<unknown> {
    return Swal.fire({ ...this.base, icon: 'success', title, html, timer: 2200, timerProgressBar: true, showConfirmButton: true, confirmButtonText: 'OK' });
  }

  error(title: string, failure: ApiFailure): Promise<unknown> {
    return Swal.fire({ ...this.base, icon: 'error', title, html: allMessages(failure).map(escapeHtml).join('<br>'), confirmButtonText: 'OK' });
  }

  /** One-time secret (temporary password): shown once, copyable, never stored by the UI. */
  secret(title: string, intro: string, secret: string): Promise<unknown> {
    return Swal.fire({
      ...this.base, icon: 'info', title, confirmButtonText: 'I have copied it',
      html: `<p class="mb-2">${escapeHtml(intro)}</p><code class="d-block p-2 bg-light border rounded fs-5 user-select-all" data-testid="temp-password">${escapeHtml(secret)}</code>
             <p class="small text-muted mt-2 mb-0">It will not be shown again. The staff member must change it at first login.</p>`,
      allowOutsideClick: false,
    });
  }
}

export function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!);
}
