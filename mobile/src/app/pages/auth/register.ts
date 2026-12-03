import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { IonBackButton, IonButtons, IonContent, IonHeader, IonTitle, IonToolbar } from '@ionic/angular/standalone';
import type { GovIdType, RegisterRequest } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { SessionFlow } from '../../core/auth/session-flow';
import { Feedback } from '../../core/native/feedback.service';
import { apiFailure } from '../../core/ui/api-error';
import { FormErrors } from './form-errors';

/** Register (Mobile PRD §5.1 "extended form"): the fields of POST /auth/register; every rule is the server's. */
@Component({
  selector: 'app-register',
  imports: [IonContent, IonHeader, IonToolbar, IonTitle, IonButtons, IonBackButton, FormsModule, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-header><ion-toolbar color="primary"><ion-buttons slot="start"><ion-back-button defaultHref="/login" text="" /></ion-buttons>
    <ion-title>Create account</ion-title></ion-toolbar></ion-header>
  <ion-content class="app-auth-bg">
    <form class="app-auth" (ngSubmit)="submit()" novalidate>
      @if (errors.general(); as g) { <p class="app-form-error" role="alert" data-testid="register-error">{{ g }}</p> }
      @for (f of fields; track f.name) {
        <label class="app-label" [for]="'r-' + f.name">{{ f.label }}</label>
        @if (f.name === 'GovIdType') {
          <select [id]="'r-' + f.name" [name]="f.name" class="app-input" [(ngModel)]="model.GovIdType" data-testid="reg-GovIdType">
            @for (t of idTypes; track t.value) { <option [value]="t.value">{{ t.label }}</option> }
          </select>
        } @else {
          <input [id]="'r-' + f.name" [name]="f.name" class="app-input" [type]="f.type" [attr.inputmode]="f.mode" [attr.autocomplete]="f.auto"
            [(ngModel)]="$any(model)[f.name]" [class.invalid]="errors.field(f.name)" [attr.aria-describedby]="'r-' + f.name + '-err'" [attr.data-testid]="'reg-' + f.name">
        }
        <p [id]="'r-' + f.name + '-err'" class="app-field-error">{{ errors.field(f.name) }}</p>
      }
      <button type="submit" class="app-btn app-btn-primary app-btn-block" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="reg-submit">
        @if (busy()) { <span class="app-spinner" aria-hidden="true"></span> } Create account</button>
      <p class="app-auth-alt">Already a member? <a routerLink="/login" class="app-link">Sign in</a></p>
    </form>
  </ion-content>`,
})
export class Register {
  private readonly auth = inject(AuthService);
  private readonly flow = inject(SessionFlow);
  private readonly feedback = inject(Feedback);
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  readonly idTypes: { value: GovIdType; label: string }[] = [
    { value: 'NIN', label: 'NIN' }, { value: 'Passport', label: 'International passport' }, { value: 'DriversLicense', label: "Driver's licence" }];
  readonly fields = [
    { name: 'FullName', label: 'Full name', type: 'text', mode: 'text', auto: 'name' },
    { name: 'Phone', label: 'Phone number', type: 'tel', mode: 'tel', auto: 'tel' },
    { name: 'Email', label: 'Email (optional)', type: 'email', mode: 'email', auto: 'email' },
    { name: 'GovIdType', label: 'ID type', type: 'text', mode: 'text', auto: 'off' },
    { name: 'GovIdNumber', label: 'ID number', type: 'text', mode: 'text', auto: 'off' },
    { name: 'Password', label: 'Password (8+ characters)', type: 'password', mode: 'text', auto: 'new-password' },
    { name: 'PasswordConfirmation', label: 'Confirm password', type: 'password', mode: 'text', auto: 'new-password' },
  ];
  model = { FullName: '', Phone: '', Email: '', GovIdType: 'NIN' as GovIdType, GovIdNumber: '', Password: '', PasswordConfirmation: '' };

  async submit(): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.errors.set(null);
    const body: RegisterRequest = { ...this.model, Email: this.model.Email.trim() || null };
    try {
      await this.flow.afterSignIn(await this.auth.register(body));
    } catch (e) {
      this.errors.set(apiFailure(e));
      this.feedback.error();
    } finally {
      this.busy.set(false);
    }
  }
}
