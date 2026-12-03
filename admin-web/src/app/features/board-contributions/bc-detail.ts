import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import { AuthService } from '../../core/auth/auth.service';
import { ErrorState } from '../../core/ui/error-state';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';
import { BcTree } from './bc-tree';

/** Board Contribution detail (Admin Web PRD §5.3): status, read-only tree, payout history, reinsertions, audit history. */
@Component({
  selector: 'da-bc-detail',
  imports: [RouterLink, StatusChip, ErrorState, Skeleton, NairaPipe, WhenPipe, BcTree],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './bc-detail.html',
})
export class BcDetail {
  readonly uuid = input.required<string>();
  private readonly api = inject(AdminApi);
  protected readonly auth = inject(AuthService);
  protected readonly res = new Resource(() => this.api.boardContribution(this.uuid()));
  protected readonly b = computed(() => this.res.data());

  ngOnInit(): void {
    this.res.load();
  }

  ngOnChanges(): void {
    if (this.res.data()) {
      this.res.data.set(null);
      this.res.load();
    }
  }

  json(v: unknown): string {
    return JSON.stringify(v, null, 2);
  }
}
