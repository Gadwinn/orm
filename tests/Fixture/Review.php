<?php

declare(strict_types=1);

namespace G\Orm\Tests\Fixture;

use G\Orm\Mapping\BelongsTo;
use G\Orm\Mapping\Column;
use G\Orm\Mapping\Id;
use G\Orm\Mapping\Table;

/**
 * Entity with two relations to the same target.
 */
#[Table('reviews')]
final class Review
{
    #[Id]
    #[Column]
    public int $id;

    #[BelongsTo(targetEntity: User::class, foreignKey: 'author_id')]
    public ?User $author = null;

    #[BelongsTo(targetEntity: User::class, foreignKey: 'reviewer_id')]
    public ?User $reviewer = null;
}
