<?php

declare(strict_types=1);

namespace app\controller;

use app\service\AssetStorage;
use app\support\Audit;
use app\support\TemporaryDownloadResponse;
use app\support\Web;
use think\Response;
use think\facade\Db;

final class MerchantAssets extends MerchantController
{
    public function previewVideo(int $id, AssetStorage $storage): Response
    {
        [$merchant] = $this->identity();
        $asset = Db::name('assets')->where('id', $id)->where('merchant_id', $merchant['id'])
            ->where('status', 'active')->where('media_type', 'video')->find();
        if (!$asset) {
            return Response::create('', 'html', 404);
        }
        try {
            $file = $this->readAsset($storage, $asset);
        } catch (\Throwable) {
            return Response::create('', 'html', 404);
        }

        $content = (string) $file['content'];
        $size = strlen($content);
        $headers = [
            'Content-Type' => $file['mime'], 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline', 'Accept-Ranges' => 'bytes', 'X-Content-Type-Options' => 'nosniff',
        ];
        $range = trim((string) $this->request->header('range', ''));
        if ($range === '') {
            return Response::create($content)->header($headers + ['Content-Length' => (string) $size]);
        }
        $invalidRange = static fn (): Response => Response::create('', 'html', 416)
            ->header($headers + ['Content-Range' => "bytes */{$size}"]);
        if (!preg_match('/^bytes=(\d{0,12})-(\d{0,12})$/D', $range, $parts) || ($parts[1] === '' && $parts[2] === '')) {
            return $invalidRange();
        }
        $start = $parts[1] === '' ? max(0, $size - (int) $parts[2]) : (int) $parts[1];
        $end = $parts[1] === '' || $parts[2] === '' ? $size - 1 : min($size - 1, (int) $parts[2]);
        if ($start > $end) {
            return $invalidRange();
        }
        return Response::create(substr($content, $start, $end - $start + 1), 'html', 206)->header($headers + [
            'Content-Range' => "bytes {$start}-{$end}/{$size}", 'Content-Length' => (string) ($end - $start + 1),
        ]);
    }

    public function downloadAsset(int $id, AssetStorage $storage): Response
    {
        [$merchant] = $this->identity();
        $asset = Db::name('assets')->where('id', $id)->where('merchant_id', $merchant['id'])
            ->where('status', 'active')->find();
        if (!$asset) {
            return Web::redirect('/workspace/jobs', '结果不存在或已删除。', 'error');
        }
        try {
            $file = $this->readAsset($storage, $asset);
        } catch (\Throwable $exception) {
            return Web::redirect('/workspace/jobs', merchant_operation_error($exception->getMessage(), '结果暂时无法下载。'), 'error');
        }

        $extension = pathinfo((string) $file['filename'], PATHINFO_EXTENSION) ?: 'png';
        return Response::create($file['content'])->header([
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="result-' . $id . '.' . $extension . '"',
            'Content-Length' => (string) strlen((string) $file['content']),
        ]);
    }

    public function downloadAssetsZip(AssetStorage $storage): Response
    {
        [$merchant, $user] = $this->identity();
        $ids = $this->request->post('asset_ids', []);
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : []), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || count($ids) > self::ASSET_EXPORT_MAX_ITEMS) {
            return Web::redirect('/workspace/jobs', '请选择 1–100 个可下载结果。', 'error');
        }
        if (!class_exists(\ZipArchive::class)) {
            return Web::redirect('/workspace/jobs', '服务器暂时无法生成压缩包。', 'error');
        }
        $assets = Db::name('assets')->where('merchant_id', $merchant['id'])->where('status', 'active')
            ->whereIn('id', $ids)->field('id,asset_type,media_type,file_url,backup_file_url')->order('id', 'asc')->select()->toArray();
        if ($assets === []) {
            return Web::redirect('/workspace/jobs', '选中的结果不存在。', 'error');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'generation-results-');
        if ($zipPath === false) {
            return Web::redirect('/workspace/jobs', '服务器无法创建临时压缩包。', 'error');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipPath);
            return Web::redirect('/workspace/jobs', '创建压缩包失败。', 'error');
        }
        $added = 0;
        $totalBytes = 0;
        try {
            foreach ($assets as $asset) {
                try {
                    $file = $this->readAsset($storage, $asset);
                    $bytes = strlen((string) $file['content']);
                    if ($totalBytes + $bytes > self::ASSET_EXPORT_MAX_BYTES) {
                        break;
                    }
                    $extension = pathinfo((string) $file['filename'], PATHINFO_EXTENSION) ?: 'png';
                    $name = sprintf('%02d-%s-%d.%s', $added + 1, $this->safeArchiveName(asset_type_label((string) $asset['asset_type'])), (int) $asset['id'], $extension);
                    if ($zip->addFromString($name, (string) $file['content'])) {
                        $added++;
                        $totalBytes += $bytes;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        } finally {
            $zip->close();
        }
        if ($added === 0) {
            @unlink($zipPath);
            return Web::redirect('/workspace/jobs', '选中的结果暂时无法读取。', 'error');
        }
        Audit::log('merchant_user', (int) $user['id'], 'generation_results.download_zip', 'generation_job', 0, $this->request->ip(), [
            'selected' => count($ids), 'added' => $added, 'source_bytes' => $totalBytes,
        ]);

        return new TemporaryDownloadResponse($zipPath, '生成结果-' . date('Ymd-His') . '.zip', 'application/zip');
    }

    private function readAsset(AssetStorage $storage, array $asset): array
    {
        return (string) ($asset['media_type'] ?? 'image') === 'video'
            ? $storage->readVideoWithBackup((string) $asset['file_url'], (string) ($asset['backup_file_url'] ?? ''))
            : $storage->readImageWithBackup((string) $asset['file_url'], (string) ($asset['backup_file_url'] ?? ''));
    }
}
