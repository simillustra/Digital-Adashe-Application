import { ChangeDetectionStrategy, Component, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { IonBackButton, IonButton, IonButtons, IonHeader, IonTitle, IonToolbar } from '@ionic/angular/standalone';
import { AuthService } from '../auth/auth.service';
import { NetworkService } from '../native/network.service';
import { UnreadService } from './unread.service';

/**
 * Page header: back button on pushed pages, title, the bell with its unread badge (Mobile PRD §3.1), and the subtle
 * offline banner under the toolbar (§4.4).
 */
@Component({
  selector: 'app-top-bar',
  imports: [IonHeader, IonToolbar, IonTitle, IonButtons, IonButton, IonBackButton, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-header [translucent]="false">
    <ion-toolbar color="primary">
      @if (back()) { <ion-buttons slot="start"><ion-back-button [defaultHref]="back()!" text="" data-testid="back" /></ion-buttons> }
      <ion-title data-testid="page-title">{{ title() }}</ion-title>
      @if (bell()) {
        <ion-buttons slot="end">
          <ion-button routerLink="/tabs/profile/notifications" class="app-bell" data-testid="bell"
            [attr.aria-label]="unread.count() ? 'Notifications, ' + unread.count() + ' unread' : 'Notifications'">
            <i class="mdi mdi-bell-outline" aria-hidden="true"></i>
            @if (unread.count() > 0) { <span class="app-bell-badge" data-testid="bell-badge" aria-hidden="true">{{ unread.count() > 99 ? '99+' : unread.count() }}</span> }
          </ion-button>
        </ion-buttons>
      }
    </ion-toolbar>
    @if (!network.online() || auth.offlineSession()) {
      <div class="app-offline" role="status" data-testid="offline-banner">
        <i class="mdi mdi-wifi-off" aria-hidden="true"></i> You are offline — showing your last saved data. Changes are paused.
      </div>
    }
  </ion-header>`,
})
export class TopBar {
  readonly title = input.required<string>();
  readonly back = input<string | null>(null);
  readonly bell = input(true);
  readonly unread = inject(UnreadService);
  readonly network = inject(NetworkService);
  readonly auth = inject(AuthService);
}
