<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migration bổ sung các cột vòng đời (archive/trash/revoke/purge) vào bảng doc_documents (TV5 / DOC-FR-05).
 * Chỉ quản lý trạng thái và nhật ký riêng, chưa xóa file vật lý.
 */
return new class extends Migration {
    public function up(): void
    {
        // === Cụm 1: Kiểm tra điều kiện tiên quyết ===
        // Bỏ qua an toàn nếu bảng doc_documents (do TV2 quản lý) chưa tồn tại
        if (! Schema::hasTable('doc_documents')) {
            return;
        }

        // === Cụm 2: Bổ sung các cột vòng đời & kiểm soát đồng thời ===
        Schema::table('doc_documents', function (Blueprint $table) {
            // Nhóm trạng thái & khóa lạc quan (dùng string thay ENUM để tương thích đa CSDL)
            if (! Schema::hasColumn('doc_documents', 'lifecycle_status')) {
                $table->string('lifecycle_status', 40)->default('active');
            }
            if (! Schema::hasColumn('doc_documents', 'previous_lifecycle_status')) {
                $table->string('previous_lifecycle_status', 40)->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'row_version')) {
                $table->unsignedBigInteger('row_version')->default(1);
            }
            if (! Schema::hasColumn('doc_documents', 'access_epoch')) {
                $table->unsignedBigInteger('access_epoch')->default(1);
            }

            // Nhóm mốc thời gian chuyển trạng thái (lưu trữ, thu hồi, thùng rác, xóa vĩnh viễn)
            if (! Schema::hasColumn('doc_documents', 'archived_at')) {
                $table->timestamp('archived_at')->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'revoked_at')) {
                $table->timestamp('revoked_at')->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'trashed_at')) {
                $table->timestamp('trashed_at')->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'eligible_purge_at')) {
                $table->timestamp('eligible_purge_at')->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'purged_at')) {
                $table->timestamp('purged_at')->nullable();
            }

            // Nhóm thông tin giải trình & người cập nhật vòng đời gần nhất
            if (! Schema::hasColumn('doc_documents', 'lifecycle_reason')) {
                $table->string('lifecycle_reason', 500)->nullable();
            }
            if (! Schema::hasColumn('doc_documents', 'lifecycle_updated_by')) {
                $table->foreignId('lifecycle_updated_by')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();
            }
        });

        // === Cụm 3: Tạo index phục vụ truy vấn danh sách & dọn thùng rác ===
        Schema::table('doc_documents', function (Blueprint $table) {
            if (! Schema::hasIndex('doc_documents', 'doc_docs_lifecycle_purge_idx')) {
                $table->index(['lifecycle_status', 'eligible_purge_at'], 'doc_docs_lifecycle_purge_idx');
            }
            if (! Schema::hasIndex('doc_documents', 'doc_docs_trashed_at_idx')) {
                $table->index('trashed_at', 'doc_docs_trashed_at_idx');
            }
            if (! Schema::hasIndex('doc_documents', 'doc_docs_archived_at_idx')) {
                $table->index('archived_at', 'doc_docs_archived_at_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('doc_documents')) {
            return;
        }

        Schema::table('doc_documents', function (Blueprint $table) {
            // === Cụm 1 (Rollback): Gỡ toàn bộ index vòng đời ===
            if (Schema::hasIndex('doc_documents', 'doc_docs_lifecycle_purge_idx')) {
                $table->dropIndex('doc_docs_lifecycle_purge_idx');
            }
            if (Schema::hasIndex('doc_documents', 'doc_docs_trashed_at_idx')) {
                $table->dropIndex('doc_docs_trashed_at_idx');
            }
            if (Schema::hasIndex('doc_documents', 'doc_docs_archived_at_idx')) {
                $table->dropIndex('doc_docs_archived_at_idx');
            }

            // === Cụm 2 (Rollback): Gỡ khóa ngoại và các cột vòng đời ===
            if (Schema::hasColumn('doc_documents', 'lifecycle_updated_by')) {
                $table->dropConstrainedForeignId('lifecycle_updated_by');
            }

            $columns = array_values(array_filter([
                'lifecycle_status',
                'previous_lifecycle_status',
                'row_version',
                'access_epoch',
                'archived_at',
                'revoked_at',
                'trashed_at',
                'eligible_purge_at',
                'purged_at',
                'lifecycle_reason',
            ], static fn (string $column): bool => Schema::hasColumn('doc_documents', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
