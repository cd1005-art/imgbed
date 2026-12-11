<?php
declare (strict_types = 1);

namespace app\index\controller;

use app\common\model\Image;
use app\common\model\Setting;
use app\common\model\User;
use app\index\controller\Base;
use think\facade\Db;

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
