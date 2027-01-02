<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tuần 2 - TV1 (DOC-FR-01 / DOC-MF-01 / DOC-RQ-CORE-01).
 * Tạo bảng doc_folders với quan hệ cha–con và chủ sở hữu.
 *
 * Tương thích đa hệ quản trị CSDL (MySQL 8, PostgreSQL 15, SQL Server 2022):
 * - Khóa chính unsignedBigInteger ($table->id()) đồng bộ với doc_acls.resource_id (TV4 PR #10).
 * - Không dùng kiểu ENUM ở tầng DB; trạng thái dùng string + hằng số trong Folder model.
 * - Dùng onDelete('no action') thay vì cascade trên FK tự tham chiếu và FK users
 *   để tránh lỗi multiple cascade paths trên SQL Server và giữ truy vết dữ liệu.
 * - Dùng parent_scope_key + normalized_name + active_unique_slot để unique tên
 *   thư mục gốc hoạt động đồng nhất (tránh khác biệt UNIQUE với NULL trên SQL Server).
 * - Tên FK / unique / index tường minh, ngắn gọn (< 64 ký tự).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doc_folders', function (Blueprint $table): void {
            $table->id();

            // Quan hệ cây cha–con (null là thư mục gốc).
            $table->unsignedBigInteger('parent_id')->nullable();

            // 'root' khi parent_id = null; ngược lại là chuỗi ID của thư mục cha.
            $table->string('parent_scope_key', 32)->default('root');

            // Chủ sở hữu thư mục (trỏ users.id kiểu bigint).
            $table->foreignId('owner_id')
                ->constrained('users', 'id', 'doc_folders_owner_fk')
                ->onDelete('no action');

            // Tên hiển thị và tên chuẩn hóa (Unicode lowercase) để kiểm tra trùng không phân biệt hoa/thường.
            $table->string('name', 180);
            $table->string('normalized_name', 180);

            // 'active' cho thư mục active/archived; gán thành chuỗi ID khi trashed (chờ chốt G0-DOC-06).
            $table->string('active_unique_slot', 32)->default('active');

            // Mặc định false (fail-closed) cho tới khi G0-DOC-05 chốt chính sách kế thừa mặc định.
            $table->boolean('inherit_acl')->default(false);

            // Độ sâu trong cây (0 = gốc).
            $table->unsignedSmallInteger('depth')->default(0);

            // Vòng đời: active | archived | trashed (không dùng DB ENUM).
            $table->string('status', 24)->default('active');

            // Optimistic concurrency và version cây (vô hiệu hóa đề xuất AI cũ khi move ở Tuần 3–5).
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('tree_version')->default(1);

            // Truy vết người tạo / người cập nhật gần nhất.
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'doc_folders_created_by_fk')
                ->onDelete('no action');

            $table->foreignId('updated_by')->nullable()
                ->constrained('users', 'id', 'doc_folders_updated_by_fk')
                ->onDelete('no action');

            $table->timestamps();

            // Khóa ngoại tự tham chiếu (khai báo sau khi định nghĩa cột id/parent_id).
            $table->foreign('parent_id', 'doc_folders_parent_fk')
                ->references('id')
                ->on('doc_folders')
                ->onDelete('no action');

            // Ngăn trùng tên trong cùng thư mục cha (kể cả gốc) mà không phụ thuộc NULL semantics.
            $table->unique(
                ['parent_scope_key', 'normalized_name', 'active_unique_slot'],
                'doc_folders_scope_name_uq'
            );

            // Index hỗ trợ truy vấn cây, chủ sở hữu và trạng thái.
            $table->index(['parent_id', 'status'], 'doc_folders_parent_status_idx');
            $table->index(['owner_id', 'status'], 'doc_folders_owner_status_idx');
            $table->index(['status', 'depth'], 'doc_folders_status_depth_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doc_folders');
    }
};
