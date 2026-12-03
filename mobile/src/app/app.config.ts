import { ApplicationConfig, inject, provideAppInitializer, provideZoneChangeDetection } from '@angular/core';
import { provideHttpClient, withFetch, withInterceptors } from '@angular/common/http';
import { PreloadAllModules, RouteReuseStrategy, provideRouter, withComponentInputBinding, withPreloading } from '@angular/router';
import { IonicRouteStrategy, provideIonicAngular } from '@ionic/angular/standalone';
import { routes } from './app.routes';
import { authInterceptor } from './core/auth/auth.interceptor';
import { AuthService } from './core/auth/auth.service';
import { NetworkService } from './core/native/network.service';
import { DeviceOnlyPushTokenSink, PushService, PushTokenSink } from './core/native/push.service';
import { reducedMotion } from './core/ui/motion';
import { SwalService } from './core/ui/swal.service';

export const appConfig: ApplicationConfig = {
  providers: [
    provideZoneChangeDetection({ eventCoalescing: true }),
    { provide: RouteReuseStrategy, useClass: IonicRouteStrategy },
    // Reduced motion (OS setting) turns off Ionic's page / overlay animations (Mobile PRD §7).
    provideIonicAngular({ mode: 'md', animated: !reducedMotion(), hardwareBackButton: true }),
    provideRouter(routes, withPreloading(PreloadAllModules), withComponentInputBinding()),
    provideHttpClient(withFetch(), withInterceptors([authInterceptor])),
    // No PRD endpoint receives device tokens yet (PHASE8_NOTES Q24): tokens stay on the device until one exists.
    { provide: PushTokenSink, useClass: DeviceOnlyPushTokenSink },
    provideAppInitializer(async () => {
      const network = inject(NetworkService);
      const auth = inject(AuthService);
      const push = inject(PushService);
      const swal = inject(SwalService);
      await network.start();
      await auth.restore();
      await push.start();
      // Dialogs must work offline too (web build: the SweetAlert2 chunk is lazy) — fetch it now, don't wait for it.
      void swal.swal();
    }),
  ],
};
