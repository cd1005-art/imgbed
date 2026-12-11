<?php
declare (strict_types = 1);

namespace app\common\service;

use app\common\model\Image;
use app\common\model\Setting;
use app\common\service\storage\StorageManager;

/**
 * 缩略图生成 / 补建
 *
 * 规则与上传时（ImageProcessor::process）保持一致：
 *  - 尺寸取 Setting('img_thumb_size')，0 = 不生成
 *  - 落盘 public/i/thumbs/年/月/日/文件名.webp（最长边不超过该值，webp q80）
 *  - 失败不改动 thumb_path，避免把可用记录写坏
 *
 * 注意：ThinkPHP 注册了 set_error_handler，GD 的 warning 会被转成 ErrorException，
 * @ 抑制符对它无效，因此所有 GD 调用必须 try/catch。
 */
class ThumbService
{
    /** 失败原因码 */
    public const E_DISABLED  = 'disabled';          // 站点设置为不生成
    public const E_NO_PATH   = 'no_path';           // 记录缺少 path
    public const E_SOURCE    = 'source_unreadable'; // 原图读不到（存储不可用）
    public const E_DECODE    = 'decode_failed';     // 原图损坏或格式不支持
    public const E_SCALE     = 'scale_failed';      // 缩放失败（内存不足等）
    public const E_WRITE     = 'write_failed';      // 缩略图落盘失败（权限/磁盘）
    public const E_SAVE      = 'save_failed';       // thumb_path 写库失败
    public const E_EXCEPTION = 'exception';

    /** 缩略图相对路径：thumbs/... .webp */
    public static function relativePath(string $path): string
    {
        return 'thumbs/' . preg_replace('/\.[a-z0-9]+$/i', '.webp', ltrim($path, '/'));
    }

    /** 缩略图物理绝对路径 */
    public static function absolutePath(string $thumbRel): string
    {
        return public_path() . 'i' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $thumbRel);
    }

    /** 站点是否启用缩略图（0 = 关闭） */
    public static function enabled(): bool
    {
        return (int)Setting::get('img_thumb_size', 480) > 0;
    }

    /**
     * 为单张图片重建缩略图
     * @param string|null $reason 失败原因码，成功时为空串
     */
    public static function rebuild(Image $image, ?string &$reason = null): bool
    {
        $reason = '';
        try {
            return self::doRebuild($image, $reason);
        } catch (\Throwable $e) {
            $reason = $reason ?: self::E_EXCEPTION;
            return false;
        }
    }

    protected static function doRebuild(Image $image, ?string &$reason): bool
    {
        $max = (int)Setting::get('img_thumb_size', 480);
        if ($max <= 0) {
            $reason = self::E_DISABLED;
            return false;
        }

        $path = trim((string)$image->path, '/');
        if ($path === '') {
            $reason = self::E_NO_PATH;
            return false;
        }

        $content = self::readSource($image, $path);
        if ($content === null || $content === '') {
            $reason = self::E_SOURCE;
            return false;
        }

        // 大图解码吃内存：160MP 的图约需 700MB，单次任务放开上限（失败不致命）
        @ini_set('memory_limit', '2048M');
        try {
            $src = imagecreatefromstring($content);
        } catch (\Throwable $e) {
            $src = false;
        }
        unset($content);
        if (!$src) {
            $reason = self::E_DECODE;
            return false;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($src);
            $reason = self::E_DECODE;
            return false;
        }

        // 与上传逻辑一致：长边超限才缩，短边等比
        try {
            if (max($w, $h) > $max) {
                $thumb = imagescale($src, $w >= $h ? $max : -1, $w >= $h ? -1 : $max, IMG_BICUBIC);
            } else {
                $thumb = imagescale($src, $w, $h);
            }
        } catch (\Throwable $e) {
            $thumb = false;
        }
        imagedestroy($src);
        if (!$thumb) {
            $reason = self::E_SCALE;
            return false;
        }

        // 付费图缩略图水印：预览图本身是可用的成品，淡水印可减少截图直接盗用
        // 文字统一取站点设置里的「水印文字」，与原图水印共用；留空则不加
        if ((int)$image->price_credits > 0
            && (int)Setting::get('paid_thumb_watermark', 0) === 1) {
            $wmText = trim((string)Setting::get('img_watermark', ''));
            if ($wmText !== '') {
                try {
                    // 35% 不透明度：比原图水印（默认 60）更淡，不干扰预览判断
                    ImageProcessor::watermark($thumb, $wmText, 'br', 35);
                } catch (\Throwable $e) {
                    // 字体缺失等情况不影响缩略图主流程
                }
            }
        }

        $thumbRel = self::relativePath($path);
        $thumbAbs = self::absolutePath($thumbRel);
        $dir      = dirname($thumbAbs);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            imagedestroy($thumb);
            $reason = self::E_WRITE;
            return false;
        }

        // 原子写入：先写 .tmp 再 rename，避免写到一半失败把已有的好文件破坏掉
        $tmpThumb = $thumbAbs . '.tmp';
        try {
            $ok = imagewebp($thumb, $tmpThumb, 80);
        } catch (\Throwable $e) {
            $ok = false;
        }
        imagedestroy($thumb);
        if (!$ok || !is_file($tmpThumb) || (int)@filesize($tmpThumb) === 0) {
            @unlink($tmpThumb);
            $reason = self::E_WRITE;
            return false;                 // 失败保留旧文件，不清空
        }
        if (!@rename($tmpThumb, $thumbAbs)) {
            @unlink($tmpThumb);
            $reason = self::E_WRITE;
            return false;
        }

        try {
            $image->save(['thumb_path' => $thumbRel, 'update_time' => time()]);
        } catch (\Throwable $e) {
            @unlink($thumbAbs);
            $reason = self::E_SAVE;
            return false;
        }
        return true;
    }

    /** 读原图内容：优先本地外链副本 public/i/，避免每次走存储拉取 */
    protected static function readSource(Image $image, string $path): ?string
    {
        $local = public_path() . 'i' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (is_file($local)) {
            $c = @file_get_contents($local);
            if ($c !== false && $c !== '') {
                return $c;
            }
        }
        try {
            return StorageManager::driver((int)$image->storage_id)->getContent($path);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 失败原因的中文说明（后台提示用） */
    public static function reasonText(string $reason): string
    {
        return [
            self::E_DISABLED  => '站点未启用缩略图',
            self::E_NO_PATH   => '记录缺少文件路径',
            self::E_SOURCE    => '原图读不到（存储不可用）',
            self::E_DECODE    => '原图损坏或格式不支持',
            self::E_SCALE     => '缩放失败（内存不足）',
            self::E_WRITE     => '缩略图写入失败（目录权限）',
            self::E_SAVE      => '数据库写入失败',
            self::E_EXCEPTION => '未知异常',
        ][$reason] ?? '未知原因';
    }

    /** 缺缩略图的数量（后台筛选提示用） */
    public static function missingCount(): int
    {
        return (int)Image::where('status', '>', 0)
            ->whereRaw("(thumb_path IS NULL OR thumb_path = '')")
            ->count();
    }
}
