<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\ItemsService;
use PHPUnit\Framework\TestCase;

/**
 * A pipeline or stage reference given to ItemsService is an id (system callers) or a uuid (the API).
 */
class ItemRefColumnTest extends TestCase
{
    public function test_integer_ids_match_the_id_column(): void
    {
        $this->assertSame('id', ItemsService::refColumn(237));
        $this->assertSame('id', ItemsService::refColumn('237'));
    }

    public function test_uuids_match_the_uuid_column(): void
    {
        $this->assertSame('uuid', ItemsService::refColumn('9b2f6a0e-3c1d-4e5f-8a7b-1c2d3e4f5a6b'));
    }

    public function test_anything_else_is_not_taken_for_an_id(): void
    {
        $this->assertSame('uuid', ItemsService::refColumn('12a'));
        $this->assertSame('uuid', ItemsService::refColumn('-5'));
        $this->assertSame('uuid', ItemsService::refColumn('1e3'));
        $this->assertSame('uuid', ItemsService::refColumn(''));
    }
}
