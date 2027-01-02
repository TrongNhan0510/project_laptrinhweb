<?php

namespace Modules\Documents\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Normalizer;

/**
 * Model đại diện một nút trong cây thư mục phân hệ Documents.
 * Truy vết: DOC-FR-01 / DOC-MF-01 / DOC-AC-01 / DOC-RQ-CORE-01.
 *
 * Bảo mật & nhất quán:
 * - Khóa gán hàng loạt ($guarded = ['*']) đồng bộ quy ước với DocumentAcl (TV4):
 *   tầng Service Tuần 3 gán từng trường đã validate, không truyền $request->all().
 * - Khóa chính integer tự tăng (unsignedBigInteger) đồng bộ doc_acls.resource_id.
 * - Hook saving kiểm tra bất biến tối thiểu (tên hợp lệ, trạng thái, self-parent/cycle).
 *   Kiểm soát đồng thời (lock), cập nhật depth toàn nhánh con, Closure Table và
 *   kiểm tra ACL nguồn/đích sẽ được thực hiện trong Service ở Tuần 3.
 */
class Folder extends Model
{
    protected $table = 'doc_folders';

    // Không cho phép mass assign trực tiếp từ input người dùng.
    protected $guarded = ['*'];

    // Trạng thái vòng đời thư mục (thay cho DB ENUM).
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';
    public const STATUS_TRASHED = 'trashed';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_ARCHIVED,
        self::STATUS_TRASHED,
    ];

    // Giá trị khóa phạm vi cho thư mục gốc và slot duy nhất khi còn hiệu lực.
    public const ROOT_SCOPE_KEY = 'root';
    public const ACTIVE_UNIQUE_SLOT = 'active';

    // Giới hạn độ dài tên thư mục (chờ xác nhận cuối cùng tại G0-DOC-02).
    public const MAX_NAME_LENGTH = 180;

    // Giới hạn bước duyệt bảo vệ khỏi vòng lặp nếu dữ liệu DB có bất thường.
    private const MAX_ANCESTOR_TRAVERSAL = 128;

    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'owner_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'inherit_acl' => 'boolean',
            'depth' => 'integer',
            'revision' => 'integer',
            'tree_version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $folder): void {
            // 1. Áp dụng giá trị mặc định an toàn nếu chưa được gán.
            $folder->status ??= self::STATUS_ACTIVE;
            $folder->inherit_acl ??= false;
            $folder->revision ??= 1;
            $folder->tree_version ??= 1;
            $folder->depth ??= 0;

            // 2. Chuẩn hóa & kiểm tra tên thư mục.
            $cleanName = self::sanitizeName((string) $folder->name);
            if (
                $cleanName === ''
                || mb_strlen($cleanName, 'UTF-8') > self::MAX_NAME_LENGTH
                || $cleanName === '.'
                || $cleanName === '..'
                || preg_match('/[\\\\\/\x00-\x1F\x7F]/u', $cleanName) !== 0
            ) {
                throw new InvalidArgumentException('Tên thư mục không hợp lệ.');
            }
            $folder->name = $cleanName;
            $folder->normalized_name = self::normalizeName($cleanName);

            // 3. Kiểm tra chủ sở hữu, trạng thái và các trường số.
            if (
                $folder->owner_id === null
                || $folder->owner_id < 1
                || ($folder->created_by !== null && $folder->created_by < 1)
                || ($folder->updated_by !== null && $folder->updated_by < 1)
                || ! in_array($folder->status, self::STATUSES, true)
                || $folder->revision < 1
                || $folder->tree_version < 1
                || $folder->depth < 0
            ) {
                throw new InvalidArgumentException('Thông tin thư mục không hợp lệ.');
            }

            // 4. Kiểm tra quan hệ cha–con và chặn tự làm cha / vòng lặp trực tiếp (DOC-AC-01).
            if ($folder->parent_id !== null) {
                if ($folder->parent_id < 1) {
                    throw new InvalidArgumentException('Mã thư mục cha không hợp lệ.');
                }

                if ($folder->exists && $folder->parent_id === (int) $folder->getKey()) {
                    throw new InvalidArgumentException('Không thể di chuyển thư mục vào chính nó.');
                }

                if ($folder->exists && $folder->isDirty('parent_id')) {
                    self::assertNoAncestorCycle((int) $folder->getKey(), $folder->parent_id);
                }

                if (! $folder->exists || $folder->isDirty('parent_id')) {
                    $parentDepth = static::query()
                        ->whereKey($folder->parent_id)
                        ->value('depth');

                    if ($parentDepth !== null) {
                        $folder->depth = (int) $parentDepth + 1;
                    }
                }
            } else {
                $folder->depth = 0;
            }

            // 5. Đồng bộ khóa phạm vi duy nhất (tránh khác biệt UNIQUE với NULL trên SQL Server).
            $folder->parent_scope_key = $folder->parent_id === null
                ? self::ROOT_SCOPE_KEY
                : (string) $folder->parent_id;

            // 6. Đồng bộ slot duy nhất cho trạng thái trashed (G0-DOC-06).
            if ($folder->status === self::STATUS_TRASHED) {
                if (! $folder->exists || (int) $folder->getKey() < 1) {
                    throw new InvalidArgumentException(
                        'Không thể tạo mới thư mục ở trạng thái thùng rác.'
                    );
                }
                $folder->active_unique_slot = (string) $folder->getKey();
            } else {
                $folder->active_unique_slot = self::ACTIVE_UNIQUE_SLOT;
            }
        });
    }

    /**
     * Cắt khoảng trắng đầu/cuối và gộp các khoảng trắng liên tiếp.
     */
    public static function sanitizeName(string $name): string
    {
        $trimmed = trim($name);

        return preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
    }

    /**
     * Chuẩn hóa tên để so trùng không phân biệt hoa/thường trên cả MySQL, PostgreSQL và SQL Server.
     */
    public static function normalizeName(string $name): string
    {
        $clean = self::sanitizeName($name);
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($clean, Normalizer::FORM_C);
            if (is_string($normalized)) {
                $clean = $normalized;
            }
        }

        return mb_strtolower($clean, 'UTF-8');
    }

    /**
     * Duyệt tổ tiên của thư mục đích để chặn tạo vòng lặp khi đổi parent_id.
     */
    private static function assertNoAncestorCycle(int $folderId, int $targetParentId): void
    {
        $cursor = $targetParentId;
        $visited = [];
        $steps = 0;

        while ($cursor !== null && $steps < self::MAX_ANCESTOR_TRAVERSAL) {
            if ($cursor === $folderId) {
                throw new InvalidArgumentException(
                    'Không thể di chuyển thư mục vào nhánh con của chính nó.'
                );
            }

            if (isset($visited[$cursor])) {
                throw new InvalidArgumentException(
                    'Phát hiện vòng lặp có sẵn trong cây thư mục đích.'
                );
            }

            $visited[$cursor] = true;
            $steps++;

            $nextParent = static::query()->whereKey($cursor)->value('parent_id');
            $cursor = $nextParent === null ? null : (int) $nextParent;
        }

        if ($cursor !== null) {
            throw new InvalidArgumentException(
                'Cây thư mục đích vượt quá giới hạn duyệt an toàn.'
            );
        }
    }

    // Quan hệ với thư mục cha.
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    // Quan hệ với các thư mục con trực tiếp.
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    // Quan hệ với chủ sở hữu thư mục.
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    // Quan hệ với người tạo.
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Quan hệ với người cập nhật gần nhất.
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // Quan hệ ACL thư mục (đồng bộ với DocumentAcl của TV4 trên nhánh dev).
    public function acls(): HasMany
    {
        return $this->hasMany(DocumentAcl::class, 'resource_id')
            ->where('resource_type', DocumentAcl::RESOURCE_FOLDER);
    }

    // Quan hệ documents() sẽ bổ sung sau khi TV2 merge Models/Document.php.

    // Lọc các thư mục gốc.
    public function scopeRoots(Builder $query): Builder
    {
        return $query->whereNull('parent_id');
    }

    // Lọc các thư mục đang hoạt động.
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    // Lọc thư mục theo trạng thái vòng đời.
    public function scopeOfStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }
}
