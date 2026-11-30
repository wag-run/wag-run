<?php

namespace App\Console\Commands;

use App\Services\DomainRecheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('oidc:check-domains')]
#[Description('Check that verified sign-in domains still have their DNS TXT record (hosted version only)')]
class CheckSignInDomains extends Command
{
    public function handle(DomainRecheck $recheck): int
    {
        $report = $recheck->run();

        $this->components->info(sprintf(
            'Checked %d, record newly missing %d, verification removed %d.',
            $report['checked'], $report['missing'], $report['removed'],
        ));

        return self::SUCCESS;
    }
}
