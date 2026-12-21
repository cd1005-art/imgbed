<?php
declare (strict_types = 1);

namespace app\admin\controller;

use app\admin\controller\Base;
use app\common\model\AdSlot;
use app\common\model\Setting;
use app\common\model\StrategyGroup;
use think\facade\Db;

/**
 * 广告管理 + 站点设置（运营模式等）
 */
class AdManage extends Base
{
    /** 广告位管理 */
    public function index()
    {
        return $this->adminView('admin/ad', [
            'page'  => 'ad',
            'slots' => AdSlot::order('sort', 'asc')->select(),
        ]);
    }

    /** 站点设置 */
    public function site()
    {
                // 水印字体列表（storage/fonts/*.ttf|otf）
        $fonts = [];
        foreach (glob(root_path() . 'storage/fonts/*.{ttf,otf,ttc}', GLOB_BRACE) ?: [] as $fp) {
            $fonts[] = basename($fp);
        }
        sort($fonts);
        $storagesForThumb = \think\facade\Db::name('storage_configs')->field('id,name,driver')->select()->toArray();

return $this->adminView('admin/site', [
            'default_audit_prompt' => \app\common\service\audit\LlmVlmDriver::defaultPrompt(),
            'fonts' => $fonts,
            'storages_for_thumb' => $storagesForThumb,
            'page'     => 'site',
            'settings' => Setting::allSettings(),
            'groups'   => StrategyGroup::where('status', 1)->select(),
            'domain'   => rtrim((string)request()->domain(), '/'),
            'env' => \app\common\service\EnvCheckService::report(),
            'credit_plans' => Db::name('credit_plans')->order('sort', 'asc')->order('id', 'asc')->select()->toArray(),
            'recharge_bonus_list' => Db::name('recharge_bonus')->order('amount', 'asc')->order('sort', 'asc')->select()->toArray(),
        ]);
    }

    /** 站点设置保存 */
    /** 充值档位：保存（新增/编辑） */
    public function planSave()
    {
        $id     = (int)$this->request->post('id', 0);
        $amount = (int)$this->request->post('amount', 0);
        $bonus  = max(0, (int)$this->request->post('bonus', 0));
        $sort   = (int)$this->request->post('sort', 0);
        $status = (int)$this->request->post('status', 1) === 1 ? 1 : 0;
        if ($amount <= 0) {
            return json(['status' => false, 'message' => '金额必须大于 0']);
        }
        $data = ['amount' => $amount, 'bonus' => $bonus, 'sort' => $sort, 'status' => $status];
        if ($id > 0) {
            Db::name('credit_plans')->where('id', $id)->update($data);
        } else {
            $data['create_time'] = time();
            Db::name('credit_plans')->insert($data);
        }
        return json(['status' => true, 'message' => '档位已保存']);
    }

    /** 充值档位：删除 */
    public function planDel(int $id)
    {
        Db::name('credit_plans')->where('id', $id)->delete();
        return json(['status' => true, 'message' => '已删除']);
    }

    /** 充值赠送活动：保存 */
    public function bonusSave()
    {
        $id     = (int)$this->request->post('id', 0);
        $amount = (int)$this->request->post('amount', 0);
        $bonus  = (int)$this->request->post('bonus', 0);
        $sort   = (int)$this->request->post('sort', 0);
        $status = (int)$this->request->post('status', 1) === 1 ? 1 : 0;
        if ($amount <= 0 || $bonus <= 0) {
            return json(['status' => false, 'message' => '满额与赠送金额必须大于 0']);
        }
        $data = ['amount' => $amount, 'bonus' => $bonus, 'sort' => $sort, 'status' => $status];
        if ($id > 0) {
            Db::name('recharge_bonus')->where('id', $id)->update($data);
        } else {
            $data['create_time'] = time();
            Db::name('recharge_bonus')->insert($data);
        }
        return json(['status' => true, 'message' => '活动已保存']);
    }

    /** 充值赠送活动：删除 */
    public function bonusDel(int $id)
    {
        Db::name('recharge_bonus')->where('id', $id)->delete();
        return json(['status' => true, 'message' => '已删除']);
    }

    /** 手动触发百度主动推送（增量：update_time 之后更新的公开图，单次上限 1000，受百度配额约束） */
    public function seoPushBaidu()
    {
        if (!\app\common\service\BaiduPushService::enabled()) {
            return json(['status' => false, 'message' => '请先开启百度推送并填写 token']);
        }
        $since  = (int)Setting::get('baidu_push_since', 0);
        $domain = \app\common\service\BaiduPushService::baseUrl();

        $rows = \app\common\model\Image::where('is_public', 1)
            ->where('audit_status', \app\common\model\Image::AUDIT_PASS)
            ->where('status', \app\common\model\Image::ST_NORMAL)
            ->where('update_time', '>=', $since)
            ->order('update_time', 'asc')->limit(\app\common\service\BaiduPushService::BATCH)->field('id,update_time')->select();

        $urls = [];
        foreach ($rows as $r) {
            $urls[] = $domain . '/p/' . (int)$r->id;
        }
        if (!$urls) {
            $urls = [$domain . '/', $domain . '/explore'];
        }

        $res = \app\common\service\BaiduPushService::push($urls);
        if ($res['ok'] && $rows) {
            // 同上：推进到最后一条的 update_time，剩余图片下次还能推
            $lastTs = 0;
            foreach ($rows as $r) {
                // 同上：模型读取器会返回格式化字符串，取原始时间戳
                $t = (int)(method_exists($r, 'getData') ? $r->getData('update_time') : $r->update_time);
                if ($t > $lastTs) {
                    $lastTs = $t;
                }
            }
            Setting::saveKey('baidu_push_since', (string)($lastTs > 0 ? $lastTs : time()));
        } elseif ($res['ok']) {
            Setting::saveKey('baidu_push_since', (string)time());
        }
        return json([
            'status'  => $res['ok'],
            'message' => $res['message'] . '（本次提交 ' . count($urls) . ' 条）',
        ]);
    }

    /** 清除 sitemap 缓存并立即重建 */
    public function seoRefresh()
    {
        $cache = root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'index' . DIRECTORY_SEPARATOR
            . 'sitemap' . DIRECTORY_SEPARATOR . 'sitemap.xml';
        @unlink($cache);
        $domain = rtrim((string)request()->domain(), '/');
        $ch = @curl_init($domain . '/sitemap.xml?refresh=1');
        if ($ch) {
            @curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
                CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $xml = (string)@curl_exec($ch);
            @curl_close($ch);
            $n = substr_count($xml, '<loc>');
            if ($n > 0) {
                return json(['status' => true, 'message' => "已重建 sitemap，共 {$n} 个 URL"]);
            }
        }
        return json(['status' => true, 'message' => '已清除缓存；由于当前会话非管理员抓取，sitemap 将在下次访问时重建']);
    }

    public function siteSave()
    {
        $allowed = [
            'site_name', 'site_favicon', 'operation_mode', 'allow_register', 'guest_group_id', 'register_group_id',
            'session_ttl_days',
            // SEO
            'sitemap_enable', 'sitemap_ttl', 'sitemap_pages', 'sitemap_include_tags',
            'sitemap_tag_min_use', 'sitemap_tag_limit', 'seo_jsonld_enable',
            // 百度主动推送
            'baidu_push_enable', 'baidu_push_token', 'baidu_push_site', 'baidu_push_auto',
            'baidu_push_auto_count', 'baidu_push_auto_hours', 'baidu_push_daily_max',
            'site_domain',
            // 站币：充值 / 提现 / 分成
            'pager_size', 'explore_per_page',
            'img_compress', 'img_webp', 'img_thumb_size', 'img_watermark', 'img_watermark_pos', 'img_watermark_opacity', 'img_exif_clean',
            'img_watermark_on',
            'img_watermark_font', 'thumb_storage_id', 'token_scopes', 'audit_max_side',
            'img_local_link', 'img_local_link_min', 'img_local_link_max',
            // 付费图防护
            'paid_thumb_watermark', 'paid_link_token', 'paid_referer_check',
            // 指纹与白名单
            'fingerprint_on', 'fingerprint_ban_distance',
            'gen_dup_on', 'gen_dup_distance', 'gen_dup_window',
            'whitelist_on', 'whitelist_distance',
            // 违规处置
            'violation_limit', 'violation_action',
            // 审核行为
            'audit_timeout', 'audit_max_tokens', 'audit_prompt', 'audit_reject_action',
            'audit_mode', 'audit_retry', 'gen_default_prompts',
            'credits_per_yuan', 'min_recharge', 'recharge_bonus_pct',
            'withdraw_enable', 'withdraw_rate', 'min_withdraw', 'withdraw_step', 'withdraw_monthly_limit', 'withdraw_fee_pct',
            'revenue_split_mode', 'share_user', 'share_ai',
        ];
        $all = $this->request->post();
        $saved = 0;

        // 登录有效期：同步写入 config/session.php（TP 的 session 过期时间）
        if (array_key_exists('session_ttl_days', $all)) {
            $days = max(1, min(365, (int)$all['session_ttl_days']));
            Setting::saveKey('session_ttl_days', (string)$days);
            $cfg = config_path() . 'session.php';
            if (is_writable($cfg)) {
                $s = (string)@file_get_contents($cfg);
                $s2 = preg_replace("/('expire'\s*=>\s*)\d+/", '${1}' . ($days * 86400), $s);
                if ($s2 !== null && $s2 !== $s) {
                    @file_put_contents($cfg, $s2);
                }
            }
        }
        foreach ($allowed as $key) {
            if (array_key_exists($key, $all)) {
                Setting::saveKey($key, (string)$all[$key]);
                $saved++;
            }
        }
        // 改了 SEO 相关配置：顺手清掉 sitemap 缓存，下次访问按新配置重建
        foreach ($allowed as $k) {
            if (str_starts_with($k, 'sitemap_') && array_key_exists($k, $all)) {
                @unlink(root_path() . 'runtime' . DIRECTORY_SEPARATOR . 'index' . DIRECTORY_SEPARATOR
                    . 'sitemap' . DIRECTORY_SEPARATOR . 'sitemap.xml');
                break;
            }
        }
        return json(['status' => true, 'message' => "已保存 {$saved} 项设置"]);
    }

    /**
     * 上传站点图标（favicon）
     * 存到 public/static/uploads/favicon/，写入 site_favicon 设置并即刻生效。
     * 只接受位图和 .ico —— 不接受 .svg（同源 svg 可内嵌脚本，有 XSS 风险）。
     */
    public function faviconUpload()
    {
        $file = $this->request->file('file');
        if (!$file) {
            return json(['status' => false, 'message' => '未收到文件']);
        }
        $ext = strtolower(pathinfo((string)$file->getOriginalName(), PATHINFO_EXTENSION));
        if (!in_array($ext, ['ico', 'png', 'jpg', 'jpeg', 'webp'], true)) {
            return json(['status' => false, 'message' => '仅支持 .ico / .png / .jpg / .webp']);
        }
        if ((int)$file->getSize() > 2 * 1024 * 1024) {
            return json(['status' => false, 'message' => '文件不能超过 2MB']);
        }
        $dir = public_path() . 'static' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'favicon';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return json(['status' => false, 'message' => '上传目录不可写']);
        }
        $name = 'favicon_' . date('Ymd_His') . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . $ext;
        try {
            $file->move($dir, $name);
        } catch (\Throwable $e) {
            return json(['status' => false, 'message' => '保存失败：' . $e->getMessage()]);
        }
        $url = '/static/uploads/favicon/' . $name;
        Setting::saveKey('site_favicon', $url);
        return json(['status' => true, 'url' => $url, 'message' => '图标已上传并生效']);
    }

    /** 审核设置 */
    public function audit()
    {
        return $this->adminView('admin/audit', [
            'page'     => 'audit',
            'settings' => Setting::allSettings(),
        ]);
    }

    /** 审核设置保存 */
    public function auditSave()
    {
        $allowed = ['default_audit_driver', 'llm_audit_endpoint', 'llm_audit_key', 'llm_audit_model'];
        $all = $this->request->post();
        $saved = 0;
        foreach ($allowed as $key) {
            if (array_key_exists($key, $all)) {
                Setting::saveKey($key, (string)$all[$key]);
                $saved++;
            }
        }
        return json(['status' => true, 'message' => "已保存 {$saved} 项审核设置"]);
    }

    /** 广告位保存 */
    public function saveSlot()
    {
        $id   = (int)$this->request->post('id', 0);
        $data = [
            'name'     => trim((string)$this->request->post('name', '')),
            'type'     => in_array($this->request->post('type'), ['html', 'image', 'js'], true)
                ? (string)$this->request->post('type') : 'html',
            'content'  => (string)$this->request->post('content', ''),
            'is_open'  => (int)$this->request->post('is_open', 0),
            'update_time' => time(),
        ];
        if ($data['name'] === '') {
            return json(['status' => false, 'message' => '广告位名必填']);
        }
        if ($id > 0) {
            Db::name('ad_slots')->where('id', $id)->update($data);
        } else {
            $data['slot_key'] = 'custom_' . bin2hex(random_bytes(3));
            $data['sort'] = 9;
            Db::name('ad_slots')->insert($data);
        }
        return json(['status' => true, 'message' => '已保存']);
    }


    /** 管理员修改密码 */
    public function password()
    {
        $admin = $this->request->loginAdmin ?? null;
        if (!$admin) {
            return redirect('/admin/login');
        }
        if ($this->request->isPost()) {
            $old = (string)$this->request->post('old_password', '');
            $new = (string)$this->request->post('new_password', '');
            $cfm = (string)$this->request->post('confirm_password', '');
            $row = Db::name('admins')->where('id', (int)$admin['id'])->find();
            if (!$row || !password_verify($old, (string)$row['password'])) {
                return json(['status' => false, 'message' => '当前密码不正确']);
            }
            if (mb_strlen($new) < 8) {
                return json(['status' => false, 'message' => '新密码至少 8 位']);
            }
            if ($new !== $cfm) {
                return json(['status' => false, 'message' => '两次输入的新密码不一致']);
            }
            Db::name('admins')->where('id', (int)$admin['id'])->update([
                'password'    => password_hash($new, PASSWORD_DEFAULT),
                'update_time' => time(),
            ]);
            $this->app->session->delete('admin_id');
            return json(['status' => true, 'message' => '密码已修改，请重新登录']);
        }
        return $this->adminView('admin/password', ['page' => 'password']);
    }
}
