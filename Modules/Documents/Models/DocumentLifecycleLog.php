<?php

namespace Modules\Documents\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Model nhật ký vòng đời tài liệu (append-only / bất biến).
 * Chốt dữ liệu audit và kiểm soát các bước chuyển trạng thái hợp lệ (DOC-FR-05).
 */
class DocumentLifecycleLog extends Model
{
    // === Cụm 1: Hằng số trạng thái, hành động & ma trận chuyển trạng thái ===
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_TRASHED = 'trashed';
    public const STATUS_DELETION_REQUESTED = 'deletion_requested';
    public const STATUS_PURGED = 'purged';

    public const ACTION_ARCHIVE = 'archive';
    public const ACTION_UNARCHIVE = 'unarchive';
    public const ACTION_REVOKE = 'revoke';
    public const ACTION_TRASH = 'trash';
    public const ACTION_RESTORE = 'restore';
    public const ACTION_REQUEST_DELETION = 'request_deletion';
    public const ACTION_REJECT_DELETION = 'reject_deletion';
    public const ACTION_CANCEL_DELETION = 'cancel_deletion';
    public const ACTION_APPROVE_AND_PURGE = 'approve_and_purge';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_ARCHIVED,
        self::STATUS_REVOKED,
        self::STATUS_TRASHED,
        self::STATUS_DELETION_REQUESTED,
        self::STATUS_PURGED,
    ];

    /**
     * Bảng ánh xạ bước chuyển hợp lệ: [trạng_thái_nguồn][hành_động] => trạng_thái_đích.
     *
     * @var array<string, array<string, string>>
     */
    private const TRANSITIONS = [
        self::STATUS_ACTIVE => [
            self::ACTION_ARCHIVE => self::STATUS_ARCHIVED,
            self::ACTION_REVOKE => self::STATUS_REVOKED,
            self::ACTION_TRASH => self::STATUS_TRASHED,
        ],
        self::STATUS_ARCHIVED => [
            self::ACTION_UNARCHIVE => self::STATUS_ACTIVE,
            self::ACTION_REVOKE => self::STATUS_REVOKED,
            self::ACTION_TRASH => self::STATUS_TRASHED,
        ],
        self::STATUS_REVOKED => [
            self::ACTION_TRASH => self::STATUS_TRASHED,
        ],
        self::STATUS_TRASHED => [
            self::ACTION_RESTORE => self::STATUS_ACTIVE,
            self::ACTION_REQUEST_DELETION => self::STATUS_DELETION_REQUESTED,
        ],
        self::STATUS_DELETION_REQUESTED => [
            self::ACTION_REJECT_DELETION => self::STATUS_TRASHED,
            self::ACTION_CANCEL_DELETION => self::STATUS_TRASHED,
            self::ACTION_APPROVE_AND_PURGE => self::STATUS_PURGED,
        ],
    ];

    // === Cụm 2: Cấu hình bảng, fillable & ép kiểu dữ liệu ===
    protected $table = 'doc_lifecycle_logs';

    // Bảng log chỉ ghi thêm mới (created_at), không sử dụng updated_at
    public $timestamps = false;

    protected $fillable = [
        'document_id',
        'scope_key',
        'actor_id',
        'action',
        'from_status',
        'to_status',
        'reason',
        'row_version_before',
        'row_version_after',
        'access_epoch_after',
        'request_ip',
        'user_agent',
        'idempotency_key',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'row_version_before' => 'integer',
            'row_version_after' => 'integer',
            'access_epoch_after' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    // === Cụm 3: Khóa bất biến dữ liệu audit (chặn sửa & xóa) ===
    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            if ($log->created_at === null) {
                $log->created_at = now();
            }
        });

        static::updating(function (): void {
            throw new LogicException('Document lifecycle logs are immutable and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Document lifecycle logs are immutable and cannot be deleted.');
        });
    }

    // === Cụm 4: Quan hệ Eloquent & query scopes ===
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function scopeForDocument(Builder $query, string $documentId): Builder
    {
        return $query->where('document_id', $documentId);
    }

    public function scopeForAction(Builder $query, string $action): Builder
    {
        return $query->where('action', $action);
    }

    // === Cụm 5: Helper kiểm tra chuyển trạng thái & ghi log audit ===
    /**
     * @return array<string, array<string, string>>
     */
    public static function allowedTransitions(): array
    {
        return self::TRANSITIONS;
    }

    public static function targetStatusFor(string $fromStatus, string $action): ?string
    {
        return self::TRANSITIONS[$fromStatus][$action] ?? null;
    }

    public static function canTransition(string $fromStatus, string $action, string $toStatus): bool
    {
        // Khôi phục từ thùng rác có thể về active hoặc giữ revoked nếu trước đó đã bị thu hồi
        if ($fromStatus === self::STATUS_TRASHED && $action === self::ACTION_RESTORE) {
            return in_array($toStatus, [self::STATUS_ACTIVE, self::STATUS_REVOKED], true);
        }

        return self::targetStatusFor($fromStatus, $action) === $toStatus;
    }

    /**
     * Tạo mới một bản ghi nhật ký chuyển trạng thái bất biến.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function recordTransition(
        string $documentId,
        string $action,
        ?string $fromStatus,
        string $toStatus,
        ?int $actorId = null,
        array $attributes = []
    ): self {
        return static::create(array_merge([
            'scope_key' => 'global',
            'reason' => null,
            'row_version_before' => null,
            'row_version_after' => null,
            'access_epoch_after' => null,
            'request_ip' => null,
            'user_agent' => null,
            'idempotency_key' => null,
            'metadata' => null,
        ], $attributes, [
            'document_id' => $documentId,
            'actor_id' => $actorId,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
        ]));
    }
}
