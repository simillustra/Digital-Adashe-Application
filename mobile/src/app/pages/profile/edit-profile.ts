import { ChangeDetectionStrategy, Component, effect, inject, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { IonContent } from '@ionic/angular/standalone';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { MemberProfile, MemberProfileUpdate } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { apiFailure } from '../../core/ui/api-error';
import { DayPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { ErrorState, Skeleton } from '../../core/ui/states';
import { SwalService } from '../../core/ui/swal.service';
import { FormErrors } from '../auth/form-errors';

/** Edit profile: identity fields read-only; email and next of kin editable (same rules as the web — server validates). */
@Component({
  selector: 'app-edit-profile',
  imports: [IonContent, FormsModule, TopBar, DayPipe, Skeleton, ErrorState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="Edit profile" back="/tabs/profile" [bell]="false" />
  <ion-content class="app-page"><div class="app-pad">
    @if (profile.loading()) { <app-skeleton [rows]="4" [height]="48" /> }
    @else if (profile.error()) { <app-error-state [failure]="profile.error()" (retry)="profile.load()" /> }
    @else if (profile.data(); as p) {
      <section class="app-card"><dl class="app-dl" data-testid="identity">
        <dt>Full name</dt><dd>{{ p.FullName }}</dd><dt>Phone</dt><dd>{{ p.Phone }}</dd>
        <dt>ID</dt><dd>{{ p.GovIdType }} · •••• {{ p.GovIdNumberLast4 }}</dd><dt>Member since</dt><dd>{{ p.CreatedAt | day }}</dd></dl>
        <p class="app-small app-muted">To change these, contact support — they are tied to your verification.</p></section>
      <form class="app-card" (ngSubmit)="save()" novalidate>
        @if (errors.general(); as g) { <p class="app-form-error" role="alert">{{ g }}</p> }
        @for (f of fields; track f.name) {
          <label class="app-label" [for]="'p-' + f.name">{{ f.label }}</label>
          <input [id]="'p-' + f.name" [name]="f.name" class="app-input" [type]="f.type" [attr.inputmode]="f.mode" [(ngModel)]="$any(model)[f.name]"
            [class.invalid]="errors.field(f.name)" [attr.data-testid]="'p-' + f.name">
          <p class="app-field-error">{{ errors.field(f.name) }}</p>
        }
        <button type="submit" class="app-btn app-btn-primary app-btn-block" [disabled]="busy()" data-testid="save-profile">Save</button>
      </form>
    }
  </div></ion-content>`,
})
export class EditProfile {
  private readonly api = inject(MemberApi);
  private readonly auth = inject(AuthService);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  readonly profile = new Resource<MemberProfile>(() => this.api.profile());
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  readonly fields = [
    { name: 'Email', label: 'Email', type: 'email', mode: 'email' },
    { name: 'NextOfKinName', label: 'Next of kin — name', type: 'text', mode: 'text' },
    { name: 'NextOfKinPhone', label: 'Next of kin — phone', type: 'tel', mode: 'tel' },
    { name: 'NextOfKinRelation', label: 'Next of kin — relationship', type: 'text', mode: 'text' },
  ];
  model = { Email: '', NextOfKinName: '', NextOfKinPhone: '', NextOfKinRelation: '' };

  constructor() {
    this.profile.load();
    effect(() => {
      const p = this.profile.data();
      if (p) {
        untracked(() => (this.model = { Email: p.Email ?? '', NextOfKinName: p.NextOfKinName ?? '', NextOfKinPhone: p.NextOfKinPhone ?? '', NextOfKinRelation: p.NextOfKinRelation ?? '' }));
      }
    });
  }

  async save(): Promise<void> {
    this.busy.set(true);
    this.errors.set(null);
    const m = this.model;
    const body: MemberProfileUpdate = { Email: m.Email.trim() || null, NextOfKinName: m.NextOfKinName.trim() || null,
      NextOfKinPhone: m.NextOfKinPhone.trim() || null, NextOfKinRelation: m.NextOfKinRelation.trim() || null };
    try {
      this.profile.data.set(await firstValueFrom(this.api.updateProfile(body)));
      void this.auth.reloadMe();
      this.feedback.success();
      await this.swal.toast('Profile updated');
    } catch (e) {
      this.errors.set(apiFailure(e));
      this.feedback.error();
    } finally {
      this.busy.set(false);
    }
  }
}
