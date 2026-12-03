import { Injectable, inject } from '@angular/core';
import type { SweetAlertIcon, SweetAlertOptions } from 'sweetalert2';
import { ApiFailure, allMessages } from './api-error';
import { Motion } from './motion';

type SwalModule = typeof import('sweetalert2');

/**
 * Every confirmation, success, error and toast goes through SweetAlert2 (Web PRD §5; native alert/confirm are forbidden).
 * The library is loaded on first use (lazy chunk, PRD §10). Popups use animate__zoomIn unless reduced motion is on.
 * On narrow screens the buttons stack full-width (Responsive addendum §4).
 */
@Injectable({ providedIn: 'root' })
export class SwalService {
  private readonly motion = inject(Motion);
  private lib: Promise<SwalModule['default']> | null = null;

  /** Load the library (also used by tests to wait for it). */
  swal(): Promise<SwalModule['default']> {
    return (this.lib ??= import('sweetalert2').then(m => m.default));
  }

  private base(): SweetAlertOptions {
    return {
      heightAuto: false,
      buttonsStyling: false,
      reverseButtons: true,
      returnFocus: true,
      customClass: {
        popup: this.motion.swalPopupClass('app-swal'),
        confirmButton: 'btn btn-brand btn-touch',
        cancelButton: 'btn btn-outline-secondary btn-touch',
        input: 'form-control',
        validationMessage: 'app-swal-validation',
      },
      showClass: this.motion.allowed ? undefined : { popup: '', backdrop: '' },
      hideClass: this.motion.allowed ? undefined : { popup: '', backdrop: '' },
    };
  }

  /**
   * Confirm, then run `action` with the dialog open (spinner, buttons disabled). Resolves to the action's result,
   * or null when cancelled. An API error is shown inside the dialog so the member can retry.
   */
  async confirm<T>(opts: { title: string; text?: string; html?: string; confirmText: string; icon?: SweetAlertIcon; danger?: boolean;
    action: () => Promise<T> }): Promise<T | null> {
    const Swal = await this.swal();
    const base = this.base();
    const r = await Swal.fire({
      ...base,
      customClass: { ...(base.customClass as object), confirmButton: `btn ${opts.danger ? 'btn-danger' : 'btn-brand'} btn-touch` },
      icon: opts.icon ?? (opts.danger ? 'warning' : 'question'),
      titleText: opts.title,
      text: opts.text,
      html: opts.html,
      showCancelButton: true,
      confirmButtonText: opts.confirmText,
      cancelButtonText: 'Cancel',
      focusCancel: !!opts.danger,
      showLoaderOnConfirm: true,
      allowOutsideClick: () => !Swal.isLoading(),
      allowEscapeKey: () => !Swal.isLoading(),
      preConfirm: async () => {
        try {
          return await opts.action();
        } catch (e) {
          const f = (e as { failure?: ApiFailure }).failure;
          Swal.showValidationMessage(f ? allMessages(f).map(escapeHtml).join(' ') : 'Please try again.');
          return false;
        }
      },
    });
    return r.isConfirmed ? (r.value as T) : null;
  }

  /**
   * A small form inside the dialog (e.g. a new Board Contribution). `submit` reads the popup's inputs and calls the API;
   * a failure is shown in the dialog and the matching inputs are marked invalid, so the member can correct and resubmit.
   */
  async form<T>(opts: { title: string; html: string; confirmText: string; icon?: SweetAlertIcon;
    submit: (popup: HTMLElement) => Promise<T> }): Promise<T | null> {
    const Swal = await this.swal();
    const base = this.base();
    const r = await Swal.fire({
      ...base,
      customClass: { ...(base.customClass as object), htmlContainer: 'app-swal-form' },
      icon: opts.icon ?? 'question',
      titleText: opts.title,
      html: opts.html,
      showCancelButton: true,
      confirmButtonText: opts.confirmText,
      cancelButtonText: 'Cancel',
      showLoaderOnConfirm: true,
      allowOutsideClick: () => !Swal.isLoading(),
      allowEscapeKey: () => !Swal.isLoading(),
      preConfirm: async () => {
        const popup = Swal.getPopup()!;
        popup.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        try {
          return await opts.submit(popup);
        } catch (e) {
          const f = (e as { failure?: ApiFailure }).failure;
          for (const field of Object.keys(f?.fields ?? {})) {
            popup.querySelector(`[name="${CSS.escape(field)}"]`)?.classList.add('is-invalid');
          }
          Swal.showValidationMessage(f ? allMessages(f).map(escapeHtml).join(' ') : 'Please try again.');
          return false;
        }
      },
    });
    return r.isConfirmed ? (r.value as T) : null;
  }

  async success(title: string, text?: string): Promise<void> {
    const Swal = await this.swal();
    await Swal.fire({ ...this.base(), icon: 'success', titleText: title, text, confirmButtonText: 'OK' });
  }

  async error(failure: ApiFailure, title = 'Unable to complete request'): Promise<void> {
    const Swal = await this.swal();
    await Swal.fire({ ...this.base(), icon: 'error', titleText: title, html: allMessages(failure).map(escapeHtml).join('<br>'), confirmButtonText: 'OK' });
  }

  /** Short toast (copy-to-clipboard feedback, Web PRD §5.2). */
  async toast(title: string, icon: SweetAlertIcon = 'success'): Promise<void> {
    const Swal = await this.swal();
    await Swal.fire({
      toast: true, position: 'top', icon, titleText: title, timer: 1600, timerProgressBar: false, showConfirmButton: false,
      customClass: { popup: 'app-toast' },
      showClass: this.motion.allowed ? undefined : { popup: '' }, hideClass: this.motion.allowed ? undefined : { popup: '' },
    });
  }
}

export function escapeHtml(s: string): string {
  return s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!);
}
