<?php

namespace Modules\Documents\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Provider của phân hệ Documents.
 *
 * Được app/Providers/ModuleServiceProvider tự động quét và đăng ký
 * (không đăng ký trùng trong bootstrap/providers.php).
 * Scanner lõi đã tự nạp Routes/web.php kèm middleware web + module.active:Documents;
 * provider này KHÔNG chạy ghi dữ liệu hoặc nghiệp vụ trong boot() vì vẫn được
 * đăng ký ngay cả khi module đang tắt ở runtime.
 *
 * Tuần 2 (TV1 - DOC-FR-01): nạp migrations và views khi thư mục tồn tại.
 * Config/config.php là metadata launcher được App\Services\ModuleRegistry đọc trực tiếp;
 * tùy chọn riêng (Config/options.php) sẽ được merge khi triển khai backend Tuần 3.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $optionsPath = __DIR__.'/../Config/options.php';
        if (is_file($optionsPath)) {
            $this->mergeConfigFrom($optionsPath, 'documents_options');
        }
    }

    public function boot(): void
    {
        $migrationsPath = __DIR__.'/../Database/Migrations';
        if (is_dir($migrationsPath)) {
            $this->loadMigrationsFrom($migrationsPath);
        }

        $viewsPath = __DIR__.'/../Resources/views';
        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, 'documents');
        }
    }
}
