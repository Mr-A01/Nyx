<?php
declare(strict_types=1);
namespace Nyx\Modules\Administration\Presentation\Http\Controllers;
use Nyx\Core\Http\Request; use Nyx\Core\Http\JsonResponse;
use Nyx\Shared\Infrastructure\Http\ApiEnvelope;
use Nyx\Shared\Infrastructure\Storage\FileStore;
use Nyx\Modules\Updates\Infrastructure\Manifest\UpdateService;
final class UpdatesController {
    /** Real relay update status; unknown is reported as unknown, never fake false. */
    public function wait(Request $r): JsonResponse {
        $store = new FileStore(defined('DATA_DIR') ? DATA_DIR : '');
        $check = (new UpdateService($store))->currentCheck();
        $epoch = ApiEnvelope::nowMs();
        return ApiEnvelope::ok([
            "changed" => $check['update_available'],
            "update_available" => $check['update_available'],
            "status" => $check['status'],
            "latest_version" => $check['latest_version'],
            "epoch" => $epoch,
            "ts_ms" => $epoch,
            "version" => $check['current_version'],
            "force_reload" => false,
        ]);
    }
}
