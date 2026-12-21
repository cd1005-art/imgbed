<?php
declare (strict_types = 1);

namespace app\index\controller;

use app\common\model\Image;
use app\common\model\Setting;
use app\common\model\User;
use app\index\controller\Base;
use think\facade\Db;
use think\Response;

/** 公开图片详情页 /p/{id} */
class Photo extends Base
{
    public function show(int $id)
    {
        $img = Image::find($id);
        if (!$img || (int)$img->status !== Image::ST_NORMAL) {
            return $this->siteView('photo/show', ['image' => null, 'notfound' => true]);
        }
        $uid = (int)(session('user_id') ?: 0);
        $isOwner = $uid > 0 && $uid === (int)$img->user_id;
        if ((int)$img->is_public !== 1 && !$isOwner) {
            return $this->siteView('photo/show', ['image' => null, 'notfound' => true]);
        }

        Db::name('images')->where('id', $id)->inc('view_count')->update();

        // 付费解锁状态：决定能否复制原图外链、SEO/分享图用缩略图还是原图
        $unlocked = (int)$img->price_credits <= 0
            || \app\common\service\CreditsService::unlocked((int)$img->id, $uid);

        // 付费外链分享（token）：开关开启时，已解锁用户复制的外链带签名，任何人可凭它看原图
        $shareToken = '';
        if ($unlocked && (int)$img->price_credits > 0
            && (int)\app\common\model\Setting::get('paid_link_token', 0) === 1) {
            $shareToken = \app\common\service\CreditsService::unlockToken((int)$img->id, $uid);
        }

        $author = null;
        if ((int)$img->is_anonymous !== 1 && (int)$img->user_id > 0) {
            $author = User::find((int)$img->user_id);
        }

        $tags = json_decode((string)($img->tags ?? '[]'), true) ?: [];

        // 相关推荐：同标签的公开图
        $related = [];
        if ($tags) {
            try {
                $tagIds = Db::name('tags')->whereIn('name', $tags)->column('id');
                if ($tagIds) {
                    $ids = Db::name('image_tags')->whereIn('tag_id', $tagIds)->column('image_id');
                    $related = Image::whereIn('id', $ids ?: [0])
                        ->where('id', '<>', $id)
                        ->where('is_public', 1)
                        ->where('audit_status', Image::AUDIT_PASS)
                        ->where('status', Image::ST_NORMAL)
                        ->order('view_count', 'desc')
                        ->limit(8)->select();
                }
            } catch (\Throwable $e) {
            }
        }

        // SEO：浏览器标题 / 分享描述
        $seoTitle = mb_substr(trim((string)$img->name), 0, 50) ?: '图片';
        $seoDesc  = implode('、', array_slice($tags, 0, 5));
        if ($seoDesc === '') {
            $seoDesc = '免费图片托管 · ' . $seoTitle;
        }

        // 结构化数据：ImageObject + BreadcrumbList
        $domain  = rtrim((string)request()->domain(), '/');
        $siteName = (string)\app\common\model\Setting::get('site_name', '逍遥图床');
        // 未解锁的付费图：SEO / og:image 只能用缩略图，否则社交平台抓取会绕过付费
        $seoPath = ((int)$img->price_credits > 0 && !$unlocked)
            ? ((string)($img->thumb_path ?? '') ?: (string)$img->path)
            : (string)$img->path;
        $imgUrl  = $domain . '/i/' . $seoPath;
        $authorName = $author && (string)$author->nickname !== ''
            ? (string)$author->nickname
            : ($author ? (string)$author->email : $siteName);

        $imageObj = [
            '@type'        => 'ImageObject',
            '@id'          => $domain . '/p/' . $img->id . '#image',
            'name'         => $seoTitle,
            'description'  => $seoDesc,
            'contentUrl'   => $imgUrl,
            'thumbnailUrl' => $imgUrl,
            'url'          => $domain . '/p/' . $img->id,
            'encodingFormat' => (string)($img->mime ?: 'image/jpeg'),
            'contentSize'  => round((int)$img->size / 1024, 1) . 'KB',
            'datePublished' => date('c', (int)($img->getData('create_time') ?: time())),
            'dateModified'  => date('c', (int)($img->getData('update_time') ?: $img->getData('create_time') ?: time())),
            'author'       => ['@type' => 'Person', 'name' => $authorName],
            'isPartOf'     => ['@type' => 'WebSite', 'name' => $siteName, 'url' => $domain . '/'],
            'interactionStatistic' => [
                '@type' => 'InteractionCounter',
                'interactionType' => 'https://schema.org/ViewAction',
                'userInteractionCount' => (int)$img->view_count,
            ],
        ];
        if ((int)$img->width > 0 && (int)$img->height > 0) {
            $imageObj['width']  = ['@type' => 'QuantitativeValue', 'value' => (int)$img->width];
            $imageObj['height'] = ['@type' => 'QuantitativeValue', 'value' => (int)$img->height];
        }

        $crumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => $domain . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => '图片广场', 'item' => $domain . '/explore'],
        ];
        if (!empty($tags[0])) {
            $crumbs[] = ['@type' => 'ListItem', 'position' => 3, 'name' => (string)$tags[0],
                'item' => $domain . '/tag?name=' . rawurlencode((string)$tags[0])];
        }
        $crumbs[] = ['@type' => 'ListItem', 'position' => count($crumbs) + 1, 'name' => $seoTitle,
            'item' => $domain . '/p/' . $img->id];

        $jsonldOn = (int)\app\common\model\Setting::get('seo_jsonld_enable', 1) === 1;
        $seoJsonld = !$jsonldOn ? '' : json_encode([
            '@context' => 'https://schema.org',
            '@graph'   => [$imageObj, ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbs]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 详情页只做预览：一律用缩略图（付费图同样清晰可见，用于判断是否值得解锁）
        // 原图需通过「复制外链」获取，付费图未解锁时该入口被锁
        $previewPath = (string)($img->thumb_path ?? '') ?: (string)$img->path;
        // 付费图不能回退原图：未解锁访问原图会 402，页面变成破图。
        // 缩略图记录存在但文件丢失时，现场补一张（一次性代价 2-6s，之后正常）
        if ((int)$img->price_credits > 0) {
            $thumbFileMissing = (string)($img->thumb_path ?? '') === ''
                || !is_file(\app\common\service\ThumbService::absolutePath((string)$img->thumb_path));
            if ($thumbFileMissing) {
                try {
                    @set_time_limit(30);
                    if (\app\common\service\ThumbService::rebuild($img)) {
                        $previewPath = (string)$img->thumb_path;
                    }
                } catch (\Throwable $e) {
                    // 补建失败保持原逻辑，不阻断详情页
                }
            }
        }

        return $this->siteView('photo/show', [
            'image'    => $img,
            'preview_path' => $previewPath,
            'seo_jsonld' => (string)$seoJsonld,
            'seo_title' => $seoTitle,
            'seo_desc'  => mb_substr($seoDesc, 0, 120),
            'seo_img'   => request()->domain() . '/i/' . $seoPath,
            'seo_url'   => request()->domain() . '/p/' . $img->id,
            'author'   => $author,
            'tags'     => $tags,
            'related'  => $related,
            'is_owner' => $isOwner,
            'can_report' => $this->canReport(),
            'unlocked'   => $unlocked,
            'share_token' => $shareToken,
            'is_login'   => $uid > 0,
            'my_credits' => $uid > 0 ? (int)(\think\facade\Db::name('users')->where('id', $uid)->value('credits') ?: 0) : 0,
            'notfound' => false,
            'protect'  => [
                'right_click' => (string)Setting::get('block_right_click', '1') === '1',
                'drag'        => (string)Setting::get('block_drag_save', '1') === '1',
                'long_press'  => (string)Setting::get('block_long_press', '1') === '1',
            ],
        ]);
    }

    /**
     * 原图查看页
     *
     * 为什么需要这一层：原图走 302 直链时最终落到网盘 CDN，CDN 返回
     * Content-Disposition: attachment，浏览器直接下载而不是显示。
     * 用 <img> 内嵌则不受 attachment 影响，能正常在页面里看原图。
     */
    public function raw(int $id)
    {
        $img = Image::find($id);
        if (!$img || (int)$img->status !== Image::ST_NORMAL) {
            return Response::create('图片不存在')->code(404);
        }
        $uid     = (int)(session('user_id') ?: 0);
        $isOwner = $uid > 0 && $uid === (int)$img->user_id;
        if ((int)$img->is_public !== 1 && !$isOwner) {
            return Response::create('图片不存在')->code(404);
        }

        // 与 /i/ 同口径的付费鉴权：作者 / 管理员 / 已解锁 / 合法分享 token
        $isAdmin = (bool)session('admin_id');
        $canView = $isOwner || $isAdmin
            || (int)\app\common\service\CreditsService::unlocked((int)$img->id, $uid);
        $token = trim((string)$this->request->param('t', ''));
        $token = preg_match('/^[a-f0-9]{32}$/i', $token) ? $token : '';
        if (!$canView && $token !== '') {
            $canView = (bool)Db::name('unlocks')
                ->where('image_id', (int)$img->id)->where('token', $token)->find();
        }
        if ((int)$img->price_credits > 0 && !$canView) {
            return Response::create('该图片为付费内容，解锁后才能查看原图')->code(402);
        }

        // 直链已通过 nginx /alist/ 反代成 https 同源地址，<img> 可直接加载
        $src = '/i/' . ltrim((string)$img->path, '/');
        if ($token !== '') {
            $src .= '?t=' . $token;
        }
        $name = htmlspecialchars((string)$img->name, ENT_QUOTES, 'UTF-8');
        $srcEsc = htmlspecialchars($src, ENT_QUOTES, 'UTF-8');

        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $name . ' · 原图</title>'
            . '<style>'
            . 'html,body{margin:0;padding:0;background:#111;height:100%}'
            . 'body{display:flex;align-items:center;justify-content:center;min-height:100vh}'
            . 'img{max-width:100vw;max-height:100vh;object-fit:contain;display:block}'
            . 'a.back{position:fixed;left:14px;top:14px;color:#fff;background:rgba(0,0,0,.45);'
            . 'padding:6px 12px;border-radius:6px;text-decoration:none;font:13px/1.4 sans-serif}'
            . 'a.back:hover{background:rgba(0,0,0,.7)}'
            . '</style></head><body>'
            . '<a class="back" href="/p/' . (int)$img->id . '">← 返回详情</a>'
            . '<img src="' . $srcEsc . '" alt="' . $name . '">'
            . '</body></html>';

        return Response::create($html)->header(['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * nginx auth_request 端点：校验 /alist/d/{bucket}/{path} 的访问权限
     *
     * /alist/d/ 反代直通 Alist，不经过图床主流程；付费图的 path 可从缩略图 URL 推断出来，
     * 如果不拦，任何人拼 /alist/d/... 就能绕过付费直接下载原图。
     * 免费图一律放行；付费图按 作者 / 管理员 / 已解锁 / 分享 token 判断。
     */
    public function imgAuth()
    {
        $uri = (string)($this->request->header('x-original-uri') ?: ($_SERVER['HTTP_X_ORIGINAL_URI'] ?? ''));
        if ($uri === '') {
            return Response::create('')->code(403);
        }
        $qpos  = strpos($uri, '?');
        $query = '';
        if ($qpos !== false) {
            $query = substr($uri, $qpos + 1);
            $uri   = substr($uri, 0, $qpos);
        }
        if (!preg_match('#^/alist/d/([^/]+)/(.+)$#', $uri, $m)) {
            return Response::create('')->code(403);
        }
        $bucket = rawurldecode($m[1]);
        $path   = rawurldecode($m[2]);

        $img = Image::where('path', $path)->where('status', Image::ST_NORMAL)->find();
        if (!$img) {
            return Response::create('')->code(403);
        }
        // 免费图：任何人可看，放行
        if ((int)$img->price_credits <= 0) {
            return Response::create('')->code(200);
        }
        // bucket 必须与图片所属存储实例一致，防止用别的实例的直链绕
        $storage = \app\common\model\StorageConfig::find((int)$img->storage_id);
        if (!$storage || (string)$storage->name !== $bucket) {
            return Response::create('')->code(403);
        }

        $uid     = (int)(session('user_id') ?: 0);
        $isOwner = $uid > 0 && $uid === (int)$img->user_id;
        $isAdmin = (bool)session('admin_id');
        $can     = $isOwner || $isAdmin
            || \app\common\service\CreditsService::unlocked((int)$img->id, $uid);
        if (!$can && $query !== '') {
            parse_str($query, $q);
            $t = trim((string)($q['t'] ?? ''));
            if ($t !== '' && preg_match('/^[a-f0-9]{32}$/i', $t)) {
                $can = (bool)Db::name('unlocks')
                    ->where('image_id', (int)$img->id)->where('token', $t)->find();
            }
        }
        return Response::create('')->code($can ? 200 : 403);
    }

    /** 解锁付费图 */
    public function unlock(int $id)
    {
        $uid = (int)(session('user_id') ?: 0);
        if ($uid <= 0) {
            return json(['status' => false, 'message' => '请先登录']);
        }
        $r = \app\common\service\CreditsService::unlock($id, $uid);
        return json(['status' => $r['ok'], 'message' => $r['message']]);
    }

    /** 举报提交（登录用户） */
    public function report(int $id)
    {
        $uid = (int)(session('user_id') ?: 0);
        if ($uid <= 0) {
            return json(['status' => false, 'message' => '请先登录']);
        }
        $user  = \app\common\model\User::find($uid);
        $group = \app\common\model\StrategyGroup::find((int)$user->group_id);
        if (!$group || (int)$group->can_report !== 1) {
            return json(['status' => false, 'message' => '当前策略组未开放举报功能']);
        }
        $reason = trim((string)$this->request->post('reason', ''));
        if ($reason === '') {
            return json(['status' => false, 'message' => '请填写举报理由']);
        }
        $r = \app\common\service\ReportService::submit($id, $uid, $reason);
        return json($r);
    }

    /** 当前访客是否可举报 */
    protected function canReport(): bool
    {
        $uid = (int)(session('user_id') ?: 0);
        if ($uid <= 0) {
            return false;
        }
        $user = \app\common\model\User::find($uid);
        if (!$user) {
            return false;
        }
        $group = \app\common\model\StrategyGroup::find((int)$user->group_id);
        return $group && (int)$group->can_report === 1;
    }

    /** 按标签聚合页 /tag/{name} */
    public function tag()
    {
        $name = urldecode(trim((string)request()->param('name', '')));
        $page = max(1, (int)request()->param('page', 1));
        $size = 24;

        $tag = Db::name('tags')->where('name', $name)->find();
        $list = [];
        $total = 0;
        if ($tag) {
            $ids = Db::name('image_tags')->where('tag_id', $tag['id'])->column('image_id');
            $list = Image::whereIn('id', $ids ?: [0])
                ->where('is_public', 1)
                ->where('audit_status', Image::AUDIT_PASS)
                ->where('status', Image::ST_NORMAL)
                ->order('id', 'desc')
                ->page($page, $size)->select();
            $total = Image::whereIn('id', $ids ?: [0])
                ->where('is_public', 1)->where('audit_status', Image::AUDIT_PASS)
                ->where('status', Image::ST_NORMAL)->count();
        }

        return $this->siteView('photo/tag', [
            'tag_name' => $name,
            'tag'      => $tag,
            'list'     => $list,
            'total'    => $total,
            'page'     => $page,
            'pages'    => (int)ceil($total / $size),
        ]);
    }
}
