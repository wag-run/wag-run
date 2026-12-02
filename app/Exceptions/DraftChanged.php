<?php

namespace App\Exceptions;

use Exception;

/**
 * A draft could not be saved because someone else saved it first.
 */
class DraftChanged extends Exception {}
