<?php
declare (strict_types = 1);

namespace app\index\controller;

use app\BaseController;
use app\common\model\Image;
use app\common\model\StorageConfig;
use app\common\service\storage\StorageManager;
use think\Response;

/**
 * 图片外链服务 /i/{path}
 * 按存储实例 url_mode：1 代理中转输出 / 2 直链 302
 */
class ImageController extends BaseController
{
    public function serve(string $path = ''): Response
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return Response::create('Image Not Found')->code(404);
        }
        // 缩略图：/i/thumbs/... 按 thumb_path 查
        $isThumb = str_starts_with($path, 'thumbs/');
        $image = Image::where($isThumb ? 'thumb_path' : 'path', $path)
            ->where('status', Image::ST_NORMAL)
            ->find();

        // 拒审 / 冻结 / 不存在 → 404（不泄露细节）
        if (!$image || (int)$image->audit_status === Image::AUDIT_REJECT) {
            return Response::create('Image Not Found')->code(404);
        }

        // 付费图：原图仅作者本人 / 已解锁用户可取；缩略图始终放行（详情页预览用）
        // 只在前端隐藏按钮没用，必须在这里拦，否则直接访问 /i/{path} 就能绕过付费
        if (!$isThumb && (int)$image->price_credits > 0) {
            $uid     = (int)(session('user_id') ?: 0);
            $isOwner = $uid > 0 && $uid === (int)$image->user_id;
            $isAdmin = (bool)session('admin_id');
            $canView = $isOwner || $isAdmin
                || \app\common\service\CreditsService::unlocked((int)$image->id, $uid);
            // 购买凭证：带合法 token 的链接谁都能看（「付费外链可分享」开启时，复制出的链接会带上）
            if (!$canView) {
                $t = trim((string)$this->request->param('t', ''));
                if ($t !== '' && preg_match('/^[a-f0-9]{32}$/i', $t)) {
                    $canView = (bool)\think\facade\Db::name('unlocks')
                        ->where('image_id', (int)$image->id)
                        ->where('token', $t)
                        ->find();
                }
            }
            if (!$canView) {
                return Response::create('该图片为付费内容，解锁后才能查看原图')
                    ->code(402)
                    ->header(['Cache-Control' => 'no-store']);
            }

            // 付费图防盗链（可选）：只允许本站页面引用；空 Referer（地址栏直接打开）放行
            if ((int)\app\common\model\Setting::get('paid_referer_check', 0) === 1) {
                $ref = (string)$this->request->header('referer', '');
                if ($ref !== '') {
                    $refHost = parse_url($ref, PHP_URL_HOST);
                    $selfHost = (string)$this->request->host();
                    if ($refHost && $selfHost && strcasecmp((string)$refHost, $selfHost) !== 0) {
                        return Response::create('该图片禁止外站引用')
                            ->code(403)
                            ->header(['Cache-Control' => 'no-store']);
                    }
                }
            }
        }

        $storage = StorageConfig::find((int)$image->storage_id);
        $urlMode = (int)($storage['url_mode'] ?? 1);

        // 直链模式：302 跳转，服务器零流量
        // ?proxy=1 强制走代理输出（查看页 https 下 <img> 内嵌原图，避免混合内容升级报错）
        $forceProxy = (int)$this->request->param('proxy', 0) === 1;
        if ($urlMode === 2 && !$forceProxy) {
            try {
                $direct = StorageManager::driver((int)$image->storage_id)->getDirectUrl($path);
                if ($direct !== '') {
                    return redirect($direct, 302);
                }
            } catch (\Throwable $e) {
                // 直链不可用降级为代理输出
            }
        }

        // 代理模式：读内容输出
        try {
            $content = StorageManager::driver((int)$image->storage_id)->getContent($path);
        } catch (\Throwable $e) {
            $content = null;
        }
        if ($content === null) {
            return Response::create('Image Not Found')->code(404);
        }

        return Response::create($content)
            ->header([
                'Content-Type'  => (string)$image->mime ?: 'image/jpeg',
                'Cache-Control' => 'public, max-age=31536000, immutable',
                'Expires'       => gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT',
                'X-Content-Type-Options' => 'nosniff',
            ]);
    }
}
