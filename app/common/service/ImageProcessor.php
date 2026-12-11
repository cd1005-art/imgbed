<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Setting;

/**
 * 图片处理：压缩 / WebP 转换 / 水印 / 缩略图 / EXIF 清理
 *
 * 只处理 GD 支持且无动画的格式（jpg/png/webp/bmp）；GIF 原样返回（保动画）。
 * 处理后返回新的临时文件路径，由调用方负责上传与清理。
 */
class ImageProcessor
{
    /** 可处理扩展名 */
    private const HANDLE = ['jpg', 'jpeg', 'png', 'webp', 'bmp'];

    /**
     * @return array{
     *   path:string|null, ext:string, width:int, height:int,
     *   thumb:string|null, bytes:int
     * }
     */
    /**
     * @param array $policy 策略组约束：max_mp / mp_action(reject|downscale|skip) / resize_side
     */
    public static function process(string $srcPath, string $ext, array $policy = []): array
    {
        $ext  = strtolower($ext);
        $info = @getimagesize($srcPath) ?: [0, 0];
        $out  = [
            'path'   => null,
            'ext'    => $ext,
            'width'  => (int)$info[0],
            'height' => (int)$info[1],
            'thumb'  => null,
            'bytes'  => (int)@filesize($srcPath),
        ];

        // 超大尺寸图：解码一份就要 宽×高×4 字节，8000×6000 已 192MB，
        // 叠加缩放/重编码副本很容易吃满内存并触发 500。
        // 按策略组规则处理：downscale=先缩到指定长边再常规处理；skip=原样存；reject 已在上游拦截。
        $megapixels = ((int)$info[0] * (int)$info[1]) / 1000000;
        $policyAction = (string)($policy['mp_action'] ?? 'skip');
        $policyMaxMp  = (int)($policy['max_mp'] ?? 0);
        $resizeSide   = max(1024, min(8192, (int)($policy['resize_side'] ?? 4096)));

        // 未配置策略时的兜底：超过 80MP 直接原样存，避免把上传打回 500
        $hardLimit = $policyMaxMp > 0 ? $policyMaxMp : 80;
        if ($megapixels > $hardLimit) {
            if ($policyAction !== 'downscale') {
                return $out;   // skip：原图原样上传
            }
            // downscale：把长边缩到 resizeSide，再走后面的压缩/缩略图流程
            $srcFile = self::downscaleTo($srcPath, $ext, (int)$info[0], (int)$info[1], $resizeSide);
            if ($srcFile !== '') {
                $srcPath = $srcFile;
                $info = @getimagesize($srcPath) ?: [0, 0];
                $out['width']  = (int)$info[0];
                $out['height'] = (int)$info[1];
                $out['bytes']  = (int)@filesize($srcPath);
                $out['_temp']  = true;
            }
        }

        $compress = (int)Setting::get('img_compress', 82);     // 0=不压缩
        $toWebp   = (int)Setting::get('img_webp', 0) === 1;
        $wmText   = trim((string)Setting::get('img_watermark', ''));
        $wmOn     = (int)Setting::get('img_watermark_on', 1) === 1;   // 原图水印独立开关
        $wmPos    = (string)Setting::get('img_watermark_pos', 'br');
        $wmOpacity= max(0, min(100, (int)Setting::get('img_watermark_opacity', 60)));
        $thumbMax = (int)Setting::get('img_thumb_size', 480);  // 0=不生成
        $cleanExif= (int)Setting::get('img_exif_clean', 1) === 1;

        // 无需处理：GIF（保动画）、全部开关关闭
        $needProcess = in_array($ext, self::HANDLE, true)
            && ($compress > 0 || $toWebp || ($wmText !== '' && $wmOn) || $thumbMax > 0 || $cleanExif);
        if (!$needProcess) {
            return $out;
        }

        @ini_set('memory_limit', '1024M');

        $img = self::load($srcPath, $ext);
        if (!$img) {
            return $out;                 // 加载失败（内存/格式异常）→ 原图直通
        }

        // 1) 缩略图：必须从「未加水印」的原图生成，否则原图水印会被一起缩进缩略图，
        //    与「付费图缩略图水印」开关叠加后变成双重水印
        if ($thumbMax > 0) {
            $thumbTmp = tempnam(sys_get_temp_dir(), 'thumb_');
            $tw = imagesx($img);
            $th = imagesy($img);
            if (max($tw, $th) > $thumbMax) {
                $thumb = imagescale($img, $tw >= $th ? $thumbMax : -1, $tw >= $th ? -1 : $thumbMax, IMG_BICUBIC);
            } else {
                $thumb = imagescale($img, $tw, $th);
            }
            if ($thumb) {
                imagewebp($thumb, $thumbTmp, 80);
                imagedestroy($thumb);
                $out['thumb'] = $thumbTmp;
            }
            if (file_exists($thumbTmp) && filesize($thumbTmp) === 0) {
                @unlink($thumbTmp);
                $out['thumb'] = null;
            }
        }

        // 2) 原图水印（字体不可用等异常不影响后续处理）
        if ($wmText !== '' && $wmOn) {
            try {
                self::watermark($img, $wmText, $wmPos, $wmOpacity);
            } catch (\Throwable $e) {
                \think\facade\Log::record('水印添加失败：' . $e->getMessage(), 'error');
            }
        }

        // 3) 重编码（压缩 + 转格式 + EXIF 清除；GD 重编码天然不保留 EXIF）
        $realMime = (string)($info['mime'] ?? '');
        $baseExt  = match ($realMime) {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            'image/bmp'  => 'bmp',
            default      => ($ext === 'jpeg' ? 'jpg' : $ext),
        };
        $targetExt  = $toWebp ? 'webp' : $baseExt;
        $tmpOut     = tempnam(sys_get_temp_dir(), 'img_');
        $quality    = $compress > 0 ? $compress : 85;
        $ok         = false;

        switch ($targetExt) {
            case 'webp':
                $ok = imagewebp($img, $tmpOut, $quality);
                break;
            case 'jpg':
                $ok = imagejpeg($img, $tmpOut, $quality);
                break;
            case 'png':
                // PNG 用压缩级别 0-9（quality 越大压缩越强，体积越小）
                $level = (int)round(min(9, max(0, ($quality / 100) * 9)));
                $ok = imagepng($img, $tmpOut, $level);
                break;
            case 'bmp':
                // GD 无 bmp 写出 → 统一转 png，避免体积暴涨
                $targetExt = 'png';
                $ok = imagepng($img, $tmpOut, 6);
                break;
            default:
                $ok = false;
        }

        imagedestroy($img);

        if (!$ok || !is_file($tmpOut) || filesize($tmpOut) < 128) {
            @unlink($tmpOut);
            return $out;                 // 编码失败 → 原图直通
        }

        // 4) 体积反而变大则回退原图（PNG 转 WebP 偶尔会变大）
        if (filesize($tmpOut) >= $out['bytes'] && !$toWebp) {
            @unlink($tmpOut);
            if ($out['thumb']) {
                // 缩略图仍可用
            }
            return $out;
        }

        $out['path']  = $tmpOut;
        $out['ext']   = $targetExt;
        $out['bytes'] = (int)filesize($tmpOut);
        [$w, $h]      = @getimagesize($tmpOut) ?: [$out['width'], $out['height']];
        $out['width']  = (int)$w;
        $out['height'] = (int)$h;

        return $out;
    }

    /** 按真实 MIME 加载为 GD 资源（扩展名可能是伪装的，例如 PNG 存成 .jpeg） */
    private static function load(string $path, string $ext)
    {
        try {
            $info = @getimagesize($path);
            $mime = (string)($info['mime'] ?? '');
            $img = match (true) {
                $mime === 'image/jpeg' => @imagecreatefromjpeg($path),
                $mime === 'image/png'  => @imagecreatefrompng($path),
                $mime === 'image/webp' => @imagecreatefromwebp($path),
                $mime === 'image/bmp'  => @imagecreatefrombmp($path),
                $mime === 'image/gif'  => @imagecreatefromgif($path),
                default                => match ($ext) {
                    'jpg', 'jpeg' => @imagecreatefromjpeg($path),
                    'png'         => @imagecreatefrompng($path),
                    'webp'        => @imagecreatefromwebp($path),
                    default       => false,
                },
            };
            if (!$img) {
                return false;
            }
            // 处理带透明通道的图（PNG/WebP）
            if (in_array($mime, ['image/png', 'image/webp'], true) || in_array($ext, ['png', 'webp'], true)) {
                imagealphablending($img, false);
                imagesavealpha($img, true);
            }
            return $img;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 文字水印（右下/左下/右上/左上）—— 公开给缩略图生成复用 */
    public static function watermark($img, string $text, string $pos, int $opacity): void
    {
        $w = imagesx($img);
        $h = imagesy($img);

        // 字号随图片宽度自适应（最小 14，最大 40）
        $fontSize = max(14, min(40, (int)($w / 40)));
        $font     = self::fontFile();
        $pad      = max(10, (int)($w * 0.02));

        if ($font !== '') {
            $box = @imagettfbbox($fontSize, 0, $font, $text);
            $tw  = $box ? abs($box[2] - $box[0]) : 0;
            $th  = $box ? abs($box[7] - $box[1]) : 0;
            if ($tw <= 0 || $th <= 0) {
                $font = '';                // 字体不可用 → 退化到位图字体
            }
        }

        if ($font === '') {
            $fontSize = 5;                 // GD 内置字体尺寸 1-5
            $tw = imagefontwidth($fontSize) * strlen($text) * 2;
            $th = imagefontheight($fontSize) * 2;
        }

        $x = match ($pos) {
            'bl', 'tl' => $pad,
            default    => max($pad, $w - $tw - $pad),
        };
        $y = match ($pos) {
            'tl', 'tr' => $pad + $th,
            default    => max($pad + $th, $h - $pad),
        };

        $alpha = (int)round(127 * (1 - $opacity / 100));
        $color = imagecolorallocatealpha($img, 255, 255, 255, $alpha);

        if ($font !== '') {
            @imagettftext($img, $fontSize, 0, $x, $y, $color, $font, $text);
        } else {
            @imagestring($img, $fontSize, $x, $y - $th, $text, $color);
        }
    }

    /** 找中文字体（Linux 优先用 fc-match 动态定位，Windows 走固定路径） */
    private static function fontFile(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        // 0) 后台指定的水印字体（storage/fonts/ 下）
        $picked = trim((string)\app\common\model\Setting::get('img_watermark_font', ''));
        if ($picked !== '') {
            $root = function_exists('root_path') ? root_path() : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
            $f = $root . 'storage/fonts/' . basename($picked);
            if (@is_file($f)) {
                return $cached = $f;
            }
        }

        // 1) Linux：fc-match 自动找可用中文字体（兼容 CentOS/Debian/Ubuntu 各种路径）
        if (function_exists('exec') && DIRECTORY_SEPARATOR === '/') {
            foreach (['Noto Sans CJK SC', 'WenQuanYi Zen Hei', 'Source Han Sans SC', 'DejaVu Sans'] as $name) {
                $out = [];
                @exec('fc-match -f "%{file}" ' . escapeshellarg($name) . ' 2>/dev/null', $out);
                $f = trim((string)($out[0] ?? ''));
                if ($f !== '' && @is_file($f) && preg_match('/\.(ttf|ttc|otf)$/i', $f)) {
                    return $cached = $f;
                }
            }
        }

        // 2) 项目内字体（open_basedir 安全区，运维放 storage/fonts/ 即可）
        $root = function_exists('root_path') ? root_path() : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR;
        foreach (glob($root . 'storage/fonts/*.{ttf,ttc,otf}', GLOB_BRACE) ?: [] as $f) {
            if (@is_file($f)) {
                return $cached = $f;
            }
        }

        // 3) 固定路径兜底
        $candidates = [
            'C:/Windows/Fonts/msyh.ttc',
            'C:/Windows/Fonts/msyhbd.ttc',
            'C:/Windows/Fonts/simhei.ttf',
            '/usr/share/fonts/google-noto-cjk/NotoSansCJK-Medium.ttc',
            '/usr/share/fonts/google-noto-cjk/NotoSansCJK-Bold.ttc',
            '/usr/share/fonts/google-noto-cjk/NotoSansCJK-Regular.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-zenhei.ttc',
            '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
        ];
        foreach ($candidates as $f) {
            if (@is_file($f)) {
                return $cached = $f;
            }
        }
        return $cached = '';
    }

    /** 把图长边缩到 $side，返回临时文件路径（失败返回空串） */
    private static function downscaleTo(string $srcPath, string $ext, int $w, int $h, int $side): string
    {
        try {
            $img = self::makeImage($srcPath, $ext);
            if (!$img) {
                return '';
            }
            $long = max($w, $h);
            if ($long <= $side) {
                imagedestroy($img);
                return '';
            }
            $scale = $side / $long;
            $nw = max(1, (int)round($w * $scale));
            $nh = max(1, (int)round($h * $scale));
            $dst = imagescale($img, $nw, $nh, IMG_BICUBIC);
            imagedestroy($img);
            if (!$dst) {
                return '';
            }
            $tmp = (string)tempnam(sys_get_temp_dir(), 'mp_');
            $ok = $ext === 'png' ? imagepng($dst, $tmp, 6) : imagejpeg($dst, $tmp, 90);
            imagedestroy($dst);
            return $ok ? $tmp : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 按扩展名解码为 GD 资源（失败返回 false） */
    private static function makeImage(string $path, string $ext)
    {
        $ext = strtolower($ext);
        if ($ext === 'jpg') { $ext = 'jpeg'; }
        $fn = [
            'jpeg' => 'imagecreatefromjpeg',
            'png'  => 'imagecreatefrompng',
            'webp' => 'imagecreatefromwebp',
            'bmp'  => 'imagecreatefrombmp',
            'gif'  => 'imagecreatefromgif',
        ][$ext] ?? '';
        if ($fn === '' || !function_exists($fn)) {
            return false;
        }
        $img = @$fn($path);
        return $img ?: false;
    }
}
