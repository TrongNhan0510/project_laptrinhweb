<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration tạo bảng doc_lifecycle_logs lưu nhật ký audit bất biến
 * cho mọi lần chuyển trạng thái vòng đời tài liệu 
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('doc_lifecycle_logs', function (Blueprint $table) {
            // === Cụm 1: Khóa chính & định danh tài liệu / phạm vi ===
            $table->id();
            // Lưu UUID tài liệu (không đặt FK cứng để giữ lại log kể cả khi tài liệu bị purge)
            $table->string('document_id', 36);
            $table->string('scope_key', 64)->default('global');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();

            // === Cụm 2: Dữ liệu chuyển trạng thái & audit ===
            $table->string('action', 40);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->text('reason')->nullable();

            // === Cụm 3: Dữ liệu đối soát phiên bản & thế hệ quyền ===
            $table->unsignedBigInteger('row_version_before')->nullable();
            $table->unsignedBigInteger('row_version_after')->nullable();
            $table->unsignedBigInteger('access_epoch_after')->nullable();

            // === Cụm 4: Ngữ cảnh request & chống thực thi trùng ===
            $table->string('request_ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->json('metadata')->nullable();
            // Bảng append-only: chỉ lưu created_at, không có updated_at
            $table->timestamp('created_at')->useCurrent();

            // === Cụm 5: Index truy vấn lịch sử (tên <= 64 ký tự) ===
            $table->index(['document_id', 'created_at'], 'doc_lc_logs_doc_created_idx');
            $table->index(['actor_id', 'created_at'], 'doc_lc_logs_actor_created_idx');
            $table->index(['action', 'created_at'], 'doc_lc_logs_action_created_idx');
            $table->index('idempotency_key', 'doc_lc_logs_idempotency_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doc_lifecycle_logs');
    }
};
