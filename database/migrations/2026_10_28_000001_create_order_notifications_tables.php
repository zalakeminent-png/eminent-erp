<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notifications about order activity (from OrderFlow). Each one is
 * addressed to one side: the office or the factory of the order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->cascadeOnDelete();
            $table->foreignId('factory_id')->nullable()->constrained('factories')->nullOnDelete();
            $table->string('audience', 10); // office | factory
            $table->string('type', 30);
            $table->string('priority', 10)->default('medium');
            $table->string('message', 500);
            $table->string('target', 120)->nullable(); // order tab to open, e.g. comments
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['company_id', 'audience', 'created_at']);
        });

        Schema::create('order_notification_reads', function (Blueprint $table) {
            $table->foreignId('notification_id')->constrained('order_notifications')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('read_at')->useCurrent();

            $table->primary(['notification_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_notification_reads');
        Schema::dropIfExists('order_notifications');
    }
};
