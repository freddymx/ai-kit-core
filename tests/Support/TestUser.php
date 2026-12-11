<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Tests\Support;

use Illuminate\Foundation\Auth\User;

/**
 * Authenticatable Eloquent model for API tests. It is never persisted: the
 * tests only need a guard user with an id for conversation scoping.
 */
final class TestUser extends User
{
    protected $guarded = [];
}
