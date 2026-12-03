import { Injectable, inject } from '@angular/core';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContributionCreated, CreateBoardContributionRequest } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { call } from '../../core/ui/api-error';
import { SwalService } from '../../core/ui/swal.service';

/**
 * "Create another Board Contribution" (Web PRD §5.1, §7.3): SweetAlert2 confirmation with the PRD's wording, the payment
 * fields of POST /board-contributions, then the PRD success dialog. Every rule (KYC VERIFIED, payment reference, referral
 * code, the amount, placement) is the server's: its error is shown in the dialog. One Idempotency-Key per dialog, reused
 * when the member corrects and resubmits, so a double submit never creates two contributions.
 */
@Injectable({ providedIn: 'root' })
export class CreateBoard {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly auth = inject(AuthService);

  async open(): Promise<BoardContributionCreated | null> {
    const key = crypto.randomUUID();
    const created = await this.swal.form<BoardContributionCreated>({
      title: 'Create another Board Contribution?',
      confirmText: 'Yes, continue',
      html: `<p class="mb-3">This requires a new ₦5,000 contribution.</p>
        <div class="text-start">
          <label class="form-label" for="bc-method">How did you pay?</label>
          <select id="bc-method" name="PaymentMethod" class="form-select mb-3" data-testid="bc-method">
            <option value="BANK_TRANSFER">Bank transfer</option>
            <option value="CASH">Cash</option>
          </select>
          <label class="form-label" for="bc-ref">Payment reference <span class="text-muted small">(bank transfers)</span></label>
          <input id="bc-ref" name="PaymentReference" class="form-control mb-3" maxlength="100" autocomplete="off" data-testid="bc-reference">
          <label class="form-label" for="bc-code">Referral code <span class="text-muted small">(optional)</span></label>
          <input id="bc-code" name="ReferralCode" class="form-control font-mono" maxlength="20" autocomplete="off" autocapitalize="characters" data-testid="bc-referral">
        </div>`,
      submit: async popup => {
        const v = (name: string) => (popup.querySelector(`[name="${name}"]`) as HTMLInputElement | HTMLSelectElement).value.trim();
        const body: CreateBoardContributionRequest = { PaymentMethod: v('PaymentMethod') as CreateBoardContributionRequest['PaymentMethod'] };
        if (v('PaymentReference')) {
          body.PaymentReference = v('PaymentReference');
        }
        if (v('ReferralCode')) {
          body.ReferralCode = v('ReferralCode').toUpperCase();
        }
        return call(this.api.createBoard(body, key));
      },
    });
    if (created) {
      void this.auth.reloadMe();
      await this.swal.success('Board Contribution Created', `Your new position is now active at ${created.BoardName}.`);
    }
    return created;
  }
}
