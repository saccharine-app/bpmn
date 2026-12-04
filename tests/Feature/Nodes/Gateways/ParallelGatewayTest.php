<?php

use Saccharine\Bpmn\Models\ProcessDefinition;
use Saccharine\Bpmn\Workflows\BpmnInterpreterWorkflow;
use Workflow\V2\Activity;
use Workflow\V2\WorkflowStub;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

// Two dummy activities to run in parallel
class ProcessPaymentActivity extends Activity
{
    // public function execute(array $userData): array
    public function handle(array $userData): array
    {
        return ['payment_status' => 'cleared'];
    }
}

class GenerateInvoiceActivity extends Activity
{
    // public function execute(array $userData): array
    public function handle(array $userData): array
    {
        return ['invoice_generated' => true];
    }
}

it('executes multiple paths in parallel and merges the payload at the join', function () {
    config(['saccharine-bpmn.activities.process_payment' => ProcessPaymentActivity::class]);
    config(['saccharine-bpmn.activities.generate_invoice' => GenerateInvoiceActivity::class]);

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
        ['bpmn_element_id' => 'End_1', 'type' => 'endEvent']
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
        ['bpmn_element_id' => 'Flow_4', 'source_node_id' => 'Gateway_Join', 'target_node_id' => 'End_1']
    ]);

    // Execute
    $workflow = WorkflowStub::make(BpmnInterpreterWorkflow::class);
    $workflow->start($version->id, ['order_id' => 123]);

    Queue::failing(function (JobFailed $event) {
        Log::error('Queue job failed', [
            'connection' => $event->connectionName,
            'job' => $event->job->resolveName(),
            'error' => $event->exception->getMessage(),
        ]);
    });

    // Artisan::call('queue:work', ['--stop-when-empty' => true]);
    for ($i = 0; $i < 20; $i++) {
        Artisan::call('queue:work', [
            '--once' => true,
            '--stop-when-empty' => true
        ]);
    }

    // Assertions
    $workflow = WorkflowStub::load($workflow->id());

    /* if ($workflow->status() === \Workflow\States\WorkflowFailedStatus::class || $workflow->status() === 'failed') {
        // Check v2 workflow_failures table
        $failure = \Illuminate\Support\Facades\DB::table('workflow_failures')
            ->orderByDesc('id')
            ->first();

        // Check failed runs in workflow_runs
        $failedRun = \Illuminate\Support\Facades\DB::table('workflow_runs')
            ->where('status', 'failed')
            ->orderByDesc('id')
            ->first();

        // Inspect recent workflow history events (which record Failure/Error events)
        $historyEvents = \Illuminate\Support\Facades\DB::table('workflow_history_events')
            ->orderByDesc('id')
            ->limit(10)
            ->get(['event_type', 'payload']);

        dd([
            'workflow_failure' => $failure,
            'failed_run'       => $failedRun,
            'recent_events'    => $historyEvents,
        ]);
    } */


    if (
        ($workflow->status() === \Workflow\V2\Enums\RunStatus::Waiting->value || $workflow->status() === 'waiting')
        ||
        ($workflow->status() === \Workflow\V2\Enums\RunStatus::Completed->value || $workflow->status() === 'completed')
    ) {
        // Get most recent workflow_run
        $lastRun = \Illuminate\Support\Facades\DB::table('workflow_runs')
            ->orderByDesc('id');
        
        // Inspect recent workflow history events (which record Failure/Error events)
        $historyEvents = \Illuminate\Support\Facades\DB::table('workflow_history_events')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['event_type', 'payload']);

        
        dd([
            'last_run'         => $lastRun,
            'recent_events'    => $historyEvents,
            'jobs' => \Illuminate\Support\Facades\DB::table('jobs')->get(),
        ]);

        dump(DB::table('jobs')->select('id', 'queue', 'attempts', 'reserved_at', 'available_at')->get()->toArray());

    }
    
    // expect($workflow->status())->toBe(\Workflow\States\WorkflowCompletedStatus::class);
    expect($workflow->status())->toBe(\Workflow\V2\Enums\RunStatus::Completed->value);
    
    $result = $workflow->output();
    expect($result)->toBeArray()
        ->and($result['order_id'])->toBe(123)
        ->and($result['payment_status'])->toBe('cleared')
        ->and($result['invoice_generated'])->toBeTrue();
});