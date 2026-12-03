import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { SwalService } from './swal.service';

/** `<app-copy-button>` (Web PRD §8): copies text and shows the short SweetAlert2 toast "Copied!" (§5.2). */
@Component({
  selector: 'app-copy-button',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<button type="button" class="btn btn-outline-brand btn-touch" [class.btn-sm]="compact()" (click)="copy()"
      [attr.aria-label]="'Copy ' + what()" data-testid="copy-button">
    <i class="mdi mdi-content-copy" aria-hidden="true"></i>@if (!compact()) { <span>Copy</span> }
  </button>`,
})
export class CopyButton {
  private readonly swal = inject(SwalService);
  readonly text = input.required<string>();
  readonly what = input('to clipboard');
  readonly compact = input(false);

  async copy(): Promise<void> {
    try {
      await navigator.clipboard.writeText(this.text());
      await this.swal.toast('Copied!');
    } catch {
      await this.swal.toast('Could not copy — select the code and copy it manually.', 'error');
    }
  }
}
