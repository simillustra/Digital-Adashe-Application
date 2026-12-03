import { Injectable, inject } from '@angular/core';
import { MemberApi } from '../api/member-api';
import type { BoardContributionCreated, CreateBoardContributionRequest } from '../api/types';
import { AuthService } from '../auth/auth.service';
import { Feedback } from '../native/feedback.service';
import { NetworkService } from '../native/network.service';
import { PushService } from '../native/push.service';
import { call } from './api-error';
import { SwalService } from './swal.service';

/**
 * Create Board Contribution from the Boards FAB (Mobile PRD §5.3, §7, §10):
 *  1. SweetAlert2 confirm, PRD wording ("Create Board Contribution?" / "This requires a ₦5,000 contribution." / Continue);
 *  2. payment step (method, reference, optional referral code) → POST /board-contributions with one Idempotency-Key;
 *     the server decides everything (KYC, reference, referral code, amount, placement) and its error stays in the dialog;
 *  3. success haptic + toast. Offline → blocked with a clear message before anything is sent.
 */
@Injectable({ providedIn: 'root' })
export class CreateBoard {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly auth = inject(AuthService);
  private readonly feedback = inject(Feedback);
  private readonly network = inject(NetworkService);
  private readonly push = inject(PushService);

  async open(): Promise<BoardContributionCreated | null> {
    try {
      this.network.assertOnline();
    } catch {
      this.feedback.error();
      await this.swal.error({ status: 0, code: 'OFFLINE', message: 'Creating a Board Contribution needs a connection. Nothing was sent.', fields: {}, network: true }, 'You are offline');
      return null;
    }
    const go = await this.swal.confirm({
      title: 'Create Board Contribution?', text: 'This requires a ₦5,000 contribution.', confirmText: 'Continue', action: async () => true,
    });
    if (!go) {
      return null;
    }
    const key = crypto.randomUUID();
    const created = await this.swal.form<BoardContributionCreated>({
      title: 'Payment details',
      confirmText: 'Create',
      icon: 'info',
      html: `<div class="swal-fields">
          <label for="bc-method">How did you pay?</label>
          <select id="bc-method" name="PaymentMethod" class="swal-input" data-testid="bc-method">
            <option value="BANK_TRANSFER">Bank transfer</option><option value="CASH">Cash</option>
          </select>
          <label for="bc-ref">Payment reference <small>(bank transfers)</small></label>
          <input id="bc-ref" name="PaymentReference" class="swal-input" maxlength="100" autocomplete="off" data-testid="bc-reference">
          <label for="bc-code">Referral code <small>(optional)</small></label>
          <input id="bc-code" name="ReferralCode" class="swal-input app-mono" maxlength="20" autocomplete="off" autocapitalize="characters" data-testid="bc-referral">
        </div>`,
      submit: async popup => {
        this.network.assertOnline();
        const v = (n: string) => (popup.querySelector(`[name="${n}"]`) as HTMLInputElement | HTMLSelectElement).value.trim();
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
      this.feedback.success();
      void this.swal.toast(`Board Contribution created — ${created.BoardName}`);
      const me = await this.auth.reloadMe().catch(() => null);
      // first BC → the moment to ask for notifications (Mobile PRD §4.6)
      void this.push.requestInContext(me?.KycStatus, me?.BoardContributionCount ?? 1);
    }
    return created;
  }
}
