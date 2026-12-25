<?php

declare(strict_types=1);

namespace G\Orm\Tests\Fixture;

use G\Orm\Mapping\Column;
use G\Orm\Mapping\Id;
use G\Orm\Mapping\Table;

/**
 * Entity whose table has a schema and a reserved word for name, and whose
 * columns are typed properties without a default value.
 */
#[Table('main."order"')]
final class Order
{
    #[Id(generated: true)]
    #[Column]
    public ?int $id = null;

    #[Column]
    public string $label;

    #[Column]
    public ?string $note;
}
