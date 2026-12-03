import { Component, NgZone, OnInit, inject } from '@angular/core';
import { Router } from '@angular/router';
import { IonApp, IonRouterOutlet, Platform } from '@ionic/angular/standalone';
import { AuthService } from './core/auth/auth.service';
import { APP, IS_NATIVE } from './core/native/plugins';
import { deepLinkRoute } from './deep-link';

/** Root shell: Ionic app + router outlet; Android hardware back (exit from a root screen) and deep links (`appUrlOpen`). */
@Component({
  selector: 'app-root',
  imports: [IonApp, IonRouterOutlet],
  template: `<ion-app><ion-router-outlet /></ion-app>`,
})
export class App implements OnInit {
  private readonly platform = inject(Platform);
  private readonly router = inject(Router);
  private readonly zone = inject(NgZone);
  private readonly auth = inject(AuthService);
  private readonly app = inject(APP);
  private readonly native = inject(IS_NATIVE);

  ngOnInit(): void {
    if (!this.native) {
      return;
    }
    // Ionic pops pushed pages and closes overlays itself (higher priority); at a root screen, back leaves the app.
    this.platform.backButton.subscribeWithPriority(-1, () => {
      const url = this.router.url.split('?')[0];
      if (['/tabs/home', '/login', '/welcome', '/lock'].includes(url)) {
        void this.app.exitApp();
      } else if (url.startsWith('/tabs/')) {
        void this.router.navigateByUrl('/tabs/home');
      }
    });
    void this.app.addListener('appUrlOpen', ({ url }) => this.zone.run(() => {
      const target = deepLinkRoute(url);
      // Signed out / locked: the guards send the member to login / unlock first.
      void this.router.navigateByUrl(this.auth.isLoggedIn() ? target : '/');
    }));
  }
}
