import { ChangeDetectionStrategy, Component } from '@angular/core';
import { IonLabel, IonTabBar, IonTabButton, IonTabs } from '@ionic/angular/standalone';

/** Five tabs for thumb reach (Mobile PRD §3.1) — labels always visible, mdi icons; each tab owns its own stack. */
@Component({
  selector: 'app-tabs',
  imports: [IonTabs, IonTabBar, IonTabButton, IonLabel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-tabs>
    <ion-tab-bar slot="bottom" data-testid="tab-bar">
      @for (t of tabs; track t.tab) {
        <ion-tab-button [tab]="t.tab" [attr.data-testid]="'tab-' + t.tab">
          <i class="mdi app-tab-icon" [class]="'mdi app-tab-icon ' + t.icon" aria-hidden="true"></i>
          <ion-label>{{ t.label }}</ion-label>
        </ion-tab-button>
      }
    </ion-tab-bar>
  </ion-tabs>`,
})
export class Tabs {
  readonly tabs = [
    { tab: 'home', label: 'Home', icon: 'mdi-view-dashboard' },
    { tab: 'boards', label: 'Boards', icon: 'mdi-account-group' },
    { tab: 'wallet', label: 'Wallet', icon: 'mdi-wallet' },
    { tab: 'benefits', label: 'Benefits', icon: 'mdi-gift' },
    { tab: 'profile', label: 'Profile', icon: 'mdi-account-circle' },
  ];
}
