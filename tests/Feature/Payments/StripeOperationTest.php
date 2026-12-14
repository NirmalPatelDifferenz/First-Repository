<?php

namespace Tests\Feature\Payments;

use App\Models\StripeOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class StripeOperationTest extends TestCase
{
    use RefreshDatabase;

    public function test_operation_is_created_with_a_uuid_and_persisted_lifecycle_fields()
    {
        $operation = $this->createPendingOperation();

        $this->assertTrue(Str::isUuid($operation->operation_uuid));
        $this->assertSame(StripeOperation::STATUS_PENDING, $operation->status);
        $this->assertSame(1250, $operation->payload['unit_amount']);
        $this->assertSame(0, $operation->attempt_count);

        $this->assertDatabaseHas('stripe_operations', [
            'id' => $operation->id,
            'operation_uuid' => $operation->operation_uuid,
            'stripe_product_create_key' => 'stripe-product-create-test-001',
            'operation_type' => StripeOperation::TYPE_CREATE_PRODUCT,
            'status' => StripeOperation::STATUS_PENDING,
            'attempt_count' => 0,
        ]);
    }

    public function test_operation_defaults_status_and_attempt_count_when_omitted()
    {
        $operation = StripeOperation::create([
            'operation_type' => StripeOperation::TYPE_DELETE_PRODUCT,
        ]);

        // In-memory model matches what is persisted, without needing refresh().
        $this->assertSame(StripeOperation::STATUS_PENDING, $operation->status);
        $this->assertSame(0, $operation->attempt_count);

        $fresh = $operation->fresh();
        $this->assertSame(StripeOperation::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, $fresh->attempt_count);
        $this->assertTrue(Str::isUuid($fresh->operation_uuid));
        $this->assertNull($fresh->started_at);
        $this->assertNull($fresh->completed_at);
    }

    public function test_operation_can_move_from_pending_to_processing_to_succeeded()
    {
        $operation = $this->createPendingOperation();

        $operation->markProcessing();

        $this->assertSame(StripeOperation::STATUS_PROCESSING, $operation->status);
        $this->assertSame(1, $operation->attempt_count);
        $this->assertNotNull($operation->started_at);

        $operation->markSucceeded([
            'product' => 'prod_lifecycle_123',
            'price' => 'price_lifecycle_123',
        ]);

        $this->assertSame(StripeOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame('prod_lifecycle_123', $operation->stripe_product_id);
        $this->assertSame('price_lifecycle_123', $operation->stripe_price_id);
        $this->assertNotNull($operation->completed_at);
    }

    public function test_operation_can_be_retried_after_a_known_failure()
    {
        $operation = $this->createPendingOperation();

        $operation->markProcessing();
        $operation->markFailed('stripe_unavailable', 'Stripe returned a temporary error.');

        $this->assertSame(StripeOperation::STATUS_FAILED, $operation->status);
        $this->assertSame('stripe_unavailable', $operation->last_error_code);
        $this->assertNotNull($operation->completed_at);

        $operation->markProcessing();

        $this->assertSame(StripeOperation::STATUS_PROCESSING, $operation->status);
        $this->assertSame(2, $operation->attempt_count);
        $this->assertNull($operation->last_error_code);
        $this->assertNull($operation->completed_at);
    }

    public function test_ambiguous_operation_requires_reconciliation_and_cannot_be_retried_directly()
    {
        $operation = $this->createPendingOperation();

        $operation->markProcessing();
        $operation->markReconciliationRequired(
            'stripe_outcome_unknown',
            'The Stripe request outcome could not be confirmed.'
        );

        $this->assertSame(StripeOperation::STATUS_RECONCILIATION_REQUIRED, $operation->status);

        $this->expectException(LogicException::class);
        $operation->markProcessing();
    }

    public function test_operation_cannot_be_completed_without_first_being_claimed()
    {
        $operation = $this->createPendingOperation();

        $this->expectException(LogicException::class);
        $operation->markSucceeded();
    }

    public function test_create_operation_cannot_succeed_without_stripe_ids()
    {
        $operation = $this->createPendingOperation();
        $operation->markProcessing();

        try {
            $operation->markSucceeded();
            $this->fail('Expected a LogicException when no Stripe IDs are supplied.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('product and price IDs', $e->getMessage());
        }

        $this->assertDatabaseHas('stripe_operations', [
            'id' => $operation->id,
            'status' => StripeOperation::STATUS_PROCESSING,
            'completed_at' => null,
            'stripe_product_id' => null,
            'stripe_price_id' => null,
        ]);
    }

    public function test_create_operation_cannot_succeed_with_only_a_product_id()
    {
        $operation = $this->createPendingOperation();
        $operation->markProcessing();

        try {
            $operation->markSucceeded(['product' => 'prod_only_123']);
            $this->fail('Expected a LogicException when the price ID is missing.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('product and price IDs', $e->getMessage());
        }

        // The rejected transition rolls back, including the product ID.
        $this->assertDatabaseHas('stripe_operations', [
            'id' => $operation->id,
            'status' => StripeOperation::STATUS_PROCESSING,
            'stripe_product_id' => null,
        ]);
    }

    public function test_create_operation_cannot_succeed_with_null_or_empty_ids()
    {
        $operation = $this->createPendingOperation();
        $operation->markProcessing();

        $this->expectException(LogicException::class);
        $operation->markSucceeded(['product' => null, 'price' => '']);
    }

    public function test_create_operation_can_succeed_using_previously_persisted_ids()
    {
        $operation = $this->createPendingOperation();
        $operation->markProcessing();

        // e.g. the product ID was saved after the product step, before the price step.
        $operation->forceFill(['stripe_product_id' => 'prod_saved_123'])->save();

        $operation->markSucceeded(['price' => 'price_new_123']);

        $this->assertSame(StripeOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertSame('prod_saved_123', $operation->stripe_product_id);
        $this->assertSame('price_new_123', $operation->stripe_price_id);
    }

    public function test_null_id_does_not_overwrite_a_previously_persisted_id()
    {
        $operation = $this->createPendingOperation();
        $operation->markProcessing();
        $operation->forceFill(['stripe_product_id' => 'prod_saved_123'])->save();

        $operation->markSucceeded(['product' => null, 'price' => 'price_new_123']);

        $this->assertSame('prod_saved_123', $operation->fresh()->stripe_product_id);
    }

    public function test_delete_operation_can_succeed_without_create_ids()
    {
        $operation = StripeOperation::create([
            'stripe_price_deactivate_key' => 'stripe-price-deactivate-test-001',
            'operation_type' => StripeOperation::TYPE_DELETE_PRODUCT,
        ]);

        $operation->markProcessing();
        $operation->markSucceeded();

        $this->assertSame(StripeOperation::STATUS_SUCCEEDED, $operation->status);
        $this->assertNotNull($operation->completed_at);
    }

    protected function createPendingOperation()
    {
        return StripeOperation::create([
            'stripe_product_create_key' => 'stripe-product-create-test-001',
            'stripe_price_create_key' => 'stripe-price-create-test-001',
            'operation_type' => StripeOperation::TYPE_CREATE_PRODUCT,
            'status' => StripeOperation::STATUS_PENDING,
            'payload' => [
                'name' => 'Test product',
                'unit_amount' => 1250,
                'currency' => 'usd',
            ],
        ]);
    }
}
