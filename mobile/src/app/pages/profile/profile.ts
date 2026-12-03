import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { IonContent, IonToggle } from '@ionic/angular/standalone';
import { AuthService } from '../../core/auth/auth.service';
import { BiometricService } from '../../core/auth/biometric.service';
import { TopBar } from '../../core/layout/top-bar';
import { UnreadService } from '../../core/layout/unread.service';
import { Feedback } from '../../core/native/feedback.service';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService } from '../../core/ui/swal.service';

/**
 * Profile (Mobile PRD §5.7): who you are + KYC status, menu to Notifications, Edit profile, Bank details, Change password,
 * biometric toggle, About; Logout (confirm) ends the session and clears secure storage (§4.5).
 */
@Component({
  selector: 'app-profile',
  imports: [IonContent, IonToggle, RouterLink, TopBar, StatusChip],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="Profile" />
  <ion-content class="app-page"><div class="app-pad">
    @if (auth.me(); as me) {
      <section class="app-card app-profile-head" data-testid="profile-head">
        <span class="app-avatar" aria-hidden="true">{{ me.FullName.charAt(0) }}</span>
        <div class="app-min0"><h1 class="app-profile-name" data-testid="profile-name">{{ me.FullName }}</h1>
          <div class="app-small app-muted">{{ me.Phone }}</div>
          <app-status-chip [status]="me.KycStatus" label="KYC" data-testid="profile-kyc" /></div>
      </section>
    }
    <nav class="app-card app-menu" aria-label="Profile">
      @for (m of menu; track m.link) {
        <a class="app-menu-item" [routerLink]="m.link" [attr.data-testid]="'menu-' + m.id"><i class="mdi" [class]="'mdi ' + m.icon" aria-hidden="true"></i>
          <span class="app-row-main">{{ m.label }}</span>
          @if (m.id === 'notifications' && unread.count() > 0) { <span class="app-count">{{ unread.count() }}</span> }
          <i class="mdi mdi-chevron-right" aria-hidden="true"></i></a>
      }
      @if (bioAvailable()) {
        <div class="app-menu-item"><i class="mdi mdi-fingerprint" aria-hidden="true"></i>
          <ion-toggle [checked]="bioOn()" (ionChange)="toggleBio($event.detail.checked)" justify="space-between" data-testid="bio-toggle">Unlock with biometrics</ion-toggle></div>
      }
    </nav>
    <button type="button" class="app-btn app-btn-danger-outline app-btn-block" (click)="logout()" data-testid="logout"><i class="mdi mdi-logout" aria-hidden="true"></i> Sign out</button>
  </div></ion-content>`,
})
export class Profile {
  readonly auth = inject(AuthService);
  readonly unread = inject(UnreadService);
  private readonly bio = inject(BiometricService);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  readonly bioAvailable = signal(false);
  readonly bioOn = signal(false);
  readonly menu = [
    { id: 'notifications', label: 'Notifications', icon: 'mdi-bell-outline', link: '/tabs/profile/notifications' },
    { id: 'edit', label: 'Edit profile', icon: 'mdi-account-edit-outline', link: '/tabs/profile/edit' },
    { id: 'bank', label: 'Bank details', icon: 'mdi-bank-outline', link: '/tabs/profile/bank' },
    { id: 'password', label: 'Change password', icon: 'mdi-lock-reset', link: '/tabs/profile/password' },
    { id: 'about', label: 'About', icon: 'mdi-information-outline', link: '/tabs/profile/about' },
  ];

  constructor() {
    void (async () => {
      this.bioAvailable.set(await this.bio.available());
      this.bioOn.set(await this.bio.enabled());
    })();
  }

  async toggleBio(on: boolean): Promise<void> {
    if (on) {
      const ok = await this.bio.enable();
      this.bioOn.set(ok);
      if (ok) { this.feedback.success(); await this.swal.toast('Biometric unlock is on'); }
    } else {
      await this.bio.disable();
      this.bioOn.set(false);
      await this.swal.toast('Biometric unlock is off', 'info');
    }
  }

  async logout(): Promise<void> {
    const ok = await this.swal.confirm({ title: 'Sign out?', text: 'This removes your session from this device. You will need your phone number and password to sign in again.',
      confirmText: 'Sign out', danger: true, action: async () => true });
    if (ok) {
      await this.auth.logout();
    }
  }
}
