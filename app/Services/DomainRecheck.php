<?php

namespace App\Services;

use App\Models\OidcDomain;
use App\Notifications\DomainVerificationNotification;
use App\Support\Audit;
use App\Support\DnsTxtLookup;
use Illuminate\Support\Facades\Notification;

/**
 * Checks every day, on the hosted version, that verified email domains still
 * have their TXT record, so a domain that has changed hands stops counting
 * as its old organization's.
 *
 * A record that has gone missing gives the organization's admins a warning
 * and a grace period ({@see OidcDomain::MISSING_RECORD_GRACE_DAYS}) to put it
 * back. If it's still missing after that, the verification is removed.
 * A lookup that fails, rather than finding no record, changes nothing.
 */
class DomainRecheck
{
    public function __construct(protected DnsTxtLookup $dns) {}

    /**
     * @return array{checked: int, missing: int, removed: int}
     */
    public function run(): array
    {
        $report = ['checked' => 0, 'missing' => 0, 'removed' => 0];

        if (config('app.self_hosted')) {
            return $report;
        }

        OidcDomain::query()->whereNotNull('verified_at')->with(['provider', 'organization'])->lazyById()
            ->each(function (OidcDomain $domain) use (&$report) {
                $report['checked']++;
                $outcome = $this->check($domain);

                if ($outcome !== null) {
                    $report[$outcome]++;
                }
            });

        return $report;
    }

    /**
     * @return 'missing'|'removed'|null what changed
     */
    public function check(OidcDomain $domain): ?string
    {
        $records = $this->dns->records($domain->txtRecordName());

        if ($records === null) {
            return null;
        }

        if (in_array($domain->txtRecordValue(), $records, true)) {
            if ($domain->record_missing_since) {
                $domain->update(['record_missing_since' => null]);
            }

            return null;
        }

        if (! $domain->record_missing_since) {
            $domain->update(['record_missing_since' => now()]);
            $this->notifyAdmins($domain, removed: false);

            return 'missing';
        }

        if ($domain->verificationRemovedOn()->isFuture()) {
            return null;
        }

        $domain->update(['verified_at' => null, 'record_missing_since' => null]);
        Audit::record('oidc_provider.domain_unverified', $domain, metadata: ['provider' => $domain->provider->name], label: $domain->domain, organization: $domain->organization);
        $this->notifyAdmins($domain, removed: true);

        return 'removed';
    }

    protected function notifyAdmins(OidcDomain $domain, bool $removed): void
    {
        Notification::send(
            $domain->organization->admins()->wherePivotNull('deactivated_at')->get(),
            new DomainVerificationNotification($domain, $removed),
        );
    }
}
