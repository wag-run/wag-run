<?php

namespace Tests\Fixtures\Packages;

use App\Engine\NodePackage;
use Illuminate\Contracts\Foundation\Application;

/**
 * A package that adds nothing, to fill a list of packages.
 */
class NamedPackage extends NodePackage
{
    public function __construct(Application $app, protected string $name, protected string $label)
    {
        parent::__construct($app);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }
}
