import { ChangeDetectionStrategy, Component } from '@angular/core';
import { IonContent } from '@ionic/angular/standalone';
import { environment } from '../../../environments/environment';
import { TopBar } from '../../core/layout/top-bar';

/** About: version + privacy policy link (Mobile PRD §9.3 store requirement), when the build has one. */
@Component({
  selector: 'app-about',
  imports: [IonContent, TopBar],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="About" back="/tabs/profile" [bell]="false" />
  <ion-content class="app-page"><div class="app-pad"><section class="app-card">
    <dl class="app-dl"><dt>App</dt><dd>Digital Adashe</dd><dt>Version</dt><dd data-testid="app-version">{{ env.version }}</dd></dl>
    @if (env.privacyPolicyUrl) { <a [href]="env.privacyPolicyUrl" target="_blank" rel="noopener" class="app-link" data-testid="privacy-link">Privacy policy</a> }
    @else { <p class="app-small app-muted">The privacy policy link is added when it is published.</p> }
  </section></div></ion-content>`,
})
export class About {
  readonly env = environment;
}
