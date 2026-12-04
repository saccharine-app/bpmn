<?php

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Saccharine\Bpmn\Models\ProcessDefinition;
use Saccharine\Bpmn\Workflows\BpmnInterpreterWorkflow;
use Workflow\V2\Activity;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\WorkflowStub;

// Two dummy activities to run in parallel
class ProcessPaymentActivity extends Activity
{
    public function handle(array $userData): array
    {
        return ['payment_status' => 'cleared'];
    }
}

class GenerateInvoiceActivity extends Activity
{
    public function handle(array $userData): array
    {
        return ['invoice_generated' => true];
    }
}

it('executes multiple paths in parallel and merges the payload at the join', function () {
    config(['saccharine-bpmn.activities.process_payment' => ProcessPaymentActivity::class]);
    config(['saccharine-bpmn.activities.generate_invoice' => GenerateInvoiceActivity::class]);

    $failedJobs = [];
    Queue::failing(function (JobFailed $event) use (&$failedJobs) {
        $failedJobs[] = [
            'connection' => $event->connectionName,
            'queue' => $event->job->getQueue(),
            'job' => $event->job->resolveName(),
            'exception' => get_class($event->exception),
            'message' => $event->exception->getMessage(),
            'file' => $event->exception->getFile() . ':' . $event->exception->getLine(),
        ];
    });

    // Scaffold Database
    $definition = ProcessDefinition::create(['name' => 'Parallel Processing', 'key' => 'parallel-test']);
    $version = $definition->versions()->create(['version' => 1, 'bpmn_xml' => '<xml/>']);

    // Nodes
    $version->nodes()->createMany([
        ['bpmn_element_id' => 'Start_1', 'type' => 'startEvent'],
        ['bpmn_element_id' => 'Gateway_Split', 'type' => 'parallelGateway'],
        ['bpmn_element_id' => 'Task_Pay', 'type' => 'serviceTask', 'implementation' => 'process_payment'],
        ['bpmn_element_id' => 'Task_Invoice', 'type' => 'serviceTask', 'implementation' => 'generate_invoice'],
        ['bpmn_element_id' => 'Gateway_Join', 'type' => 'parallelGateway'],
        ['bpmn_element_id' => 'End_1', 'type' => 'endEvent'],
    ]);

    // Edges
    $version->edges()->createMany([
        ['bpmn_element_id' => 'Flow_1', 'source_node_id' => 'Start_1', 'target_node_id' => 'Gateway_Split'],

        // The Split
        ['bpmn_element_id' => 'Flow_2a', 'source_node_id' => 'Gateway_Split', 'target_node_id' => 'Task_Pay'],
        ['bpmn_element_id' => 'Flow_2b', 'source_node_id' => 'Gateway_Split', 'target_node_id' => 'Task_Invoice'],

        // The Join
        ['bpmn_element_id' => 'Flow_3a', 'source_node_id' => 'Task_Pay', 'target_node_id' => 'Gateway_Join'],
        ['bpmn_element_id' => 'Flow_3b', 'source_node_id' => 'Task_Invoice', 'target_node_id' => 'Gateway_Join'],

        // Post-Join
        ['bpmn_element_id' => 'Flow_4', 'source_node_id' => 'Gateway_Join', 'target_node_id' => 'End_1'],
    ]);

    // Execute
    $workflow = WorkflowStub::make(BpmnInterpreterWorkflow::class);
    $workflow->start($version->id, ['order_id' => 123]);

    for ($i = 0; $i < 20; $i++) {
        Artisan::call('queue:work', [
            '--once' => true,
            '--stop-when-empty' => true,
        ]);
    }

    // Reload parent workflow
    $workflow = WorkflowStub::load($workflow->id());

    // Print diagnostics to stderr without aborting the test suite
    $diagnostics = [
        'env' => [
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'queue_default' => config('queue.default'),
            'cache_default' => config('cache.default'),
            'db_default' => config('database.default'),
            'workflow_serializer' => config('workflow.serializer'),
        ],
        'parent_workflow' => [
            'id' => $workflow->id(),
            'status' => $workflow->status(),
        ],
        'failed_jobs' => $failedJobs,
        'workflow_runs' => Schema::hasTable('workflow_runs')
            ? DB::table('workflow_runs')
                ->orderBy('id')
                ->get(['id', 'workflow_instance_id', 'run_number', 'workflow_class', 'status', 'closed_reason', 'queue', 'last_history_sequence', 'started_at', 'closed_at'])
                ->toArray()
            : 'table missing',
        'workflow_tasks' => Schema::hasTable('workflow_tasks')
            ? DB::table('workflow_tasks')
                ->orderBy('id')
                ->get(['id', 'type', 'status', 'queue', 'attempt_count', 'repair_count', 'available_at', 'leased_at', 'lease_owner'])
                ->toArray()
            : 'table missing',
        'workflow_failures' => Schema::hasTable('workflow_failures')
            ? DB::table('workflow_failures')->orderBy('id')->get()->toArray()
            : 'table missing',
        'history_events' => Schema::hasTable('workflow_history_events')
            ? DB::table('workflow_history_events')
                ->orderBy('id')
                ->get(['id', 'workflow_run_id', 'sequence', 'event_type', 'payload'])
                ->toArray()
            : 'table missing',
        'remaining_jobs' => Schema::hasTable('jobs')
            ? DB::table('jobs')
                ->select('id', 'queue', 'attempts', 'reserved_at', 'available_at')
                ->get()
                ->toArray()
            : 'table missing',
    ];

    fwrite(STDERR, "\n=== PARALLEL GATEWAY DIAGNOSTICS ===\n" . json_encode($diagnostics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n=== END DIAGNOSTICS ===\n");

    // Assertions
    expect($workflow->status())->toBe(RunStatus::Completed->value);

    $result = $workflow->output();
    expect($result)->toBeArray()
        ->and($result['order_id'])->toBe(123)
        ->and($result['payment_status'])->toBe('cleared')
        ->and($result['invoice_generated'])->toBeTrue();
});