<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QueueTablesTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_database_queue_tables_exist_and_accept_jobs(): void
    {
        foreach (['jobs', 'job_batches', 'failed_jobs'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing table: {$table}");
        }

        Queue::connection('database')->pushRaw('{"job":"test"}');

        $this->assertSame(1, Queue::connection('database')->size());
    }
}
