<?php
declare (strict_types = 1);

namespace app\admin\controller;

use app\admin\controller\Base;
use app\common\model\Image;
use app\common\model\Setting;
use app\common\model\UploadLog;
use think\facade\Db;

/**
 * 图片管理：列表 / 搜索 / 冻结 / 解冻 / 删除
 */
class ImageManage extends Base
{
    public function index()
    {
        $page   = max(1, (int)$this->request->param('page', 1));
        // 每页条数：20/50/100/200，默认 20
        $size = (int)$this->request->param('per_page', 20);
        if (!in_array($size, [20, 50, 100, 200], true)) { $size = 20; }
        $kw      = trim((string)$this->request->param('kw', ''));
        $ufilter = trim((string)$this->request->param('ufilter', ''));
        $tag     = trim((string)$this->request->param('tag', ''));
        $sid     = (int)$this->request->param('sid', 0);       // 存储实例
        $audit  = (string)$this->request->param('audit', ''); // 审核状态 0/1/2/3
        $status = (string)$this->request->param('status', '');// 状态 1正常/2冻结
        $dfrom  = (string)$this->request->param('dfrom', '');  // 起始日期 Y-m-d
        $dto    = (string)$this->request->param('dto', '');    // 结束日期 Y-m-d
        $public = (string)$this->request->param('public', '');  // 公开状态 1公开/0私密
        $smin   = (int)$this->request->param('smin', 0);        // 最小体积 KB
        $smax   = (int)$this->request->param('smax', 0);        // 最大体积 KB
        $thumb  = (string)$this->request->param('thumb', '');   // 缩略图 1有/0无

        $build = function () use ($kw, $ufilter, $tag, $sid, $audit, $status, $dfrom, $dto, $smin, $smax, $public, $thumb) {
            $q = Image::alias('i')->leftJoin('img_users u', 'u.id = i.user_id')
                ->field('i.*, u.nickname as user_nickname, u.email as user_email')
                ->where('i.status', '>', 0);
            // 关键字：同时匹配标题与存储路径（列表展示的是存储文件名，只搜标题会搜不到）
            if ($kw !== '') {
                $q->where(function ($qq) use ($kw) {
                    $qq->where('i.name', 'like', '%' . $kw . '%')
                       ->whereOr('i.path', 'like', '%' . $kw . '%');
                });
            }
            if ($ufilter !== '') {
                $q->where(function ($qq) use ($ufilter) {
                    if ($ufilter === '游客' || strtolower($ufilter) === 'guest') {
                        $qq->where('i.user_id', 0);          // 游客（未登录）图片
                    } elseif (ctype_digit($ufilter)) {
                        $qq->where('i.user_id', (int)$ufilter);
                    } else {
                        $qq->where('u.email', 'like', '%' . $ufilter . '%')
                           ->whereOr('u.nickname', 'like', '%' . $ufilter . '%');
                    }
                });
            }
            if ($tag !== '')    { $q->where('i.tags', 'like', '%"' . $tag . '"%'); }
            if ($sid > 0)       { $q->where('i.storage_id', $sid); }
            if ($public !== '') { $q->where('i.is_public', (int)$public); }
            if ($smin > 0)      { $q->where('i.size', '>=', $smin * 1024); }
            if ($smax > 0)      { $q->where('i.size', '<=', $smax * 1024); }
            if ($audit !== '')  { $q->where('i.audit_status', (int)$audit); }
            if ($status !== '') { $q->where('i.status', (int)$status); }
            if ($dfrom !== '')  { $q->where('i.create_time', '>=', strtotime($dfrom . ' 00:00:00')); }
            if ($dto !== '')    { $q->where('i.create_time', '<=', strtotime($dto . ' 23:59:59')); }
            // 缩略图状态：用于筛出缺失的图手动补建
            if ($thumb === '1') {
                $q->whereRaw("i.thumb_path IS NOT NULL AND i.thumb_path <> ''");
            } elseif ($thumb === '0') {
                $q->whereRaw("(i.thumb_path IS NULL OR i.thumb_path = '')");
            }
            return $q;
        };

        $list  = $build()->order('i.id', 'desc')->page($page, $size)->select()->each(function ($item) {
            $item['user_display'] = (int)$item['user_id'] === 0
                ? '游客'
                : ($item['user_nickname'] ?: ($item['user_email'] ?: ('ID:' . $item['user_id'])));
            // 审核结论摘要 + 模型名（多模型下标注哪张图由哪个模型判定）
            $log = Db::name('audit_logs')->where('image_id', $item['id'])->order('id', 'desc')->find();
            $item['audit_hint'] = $log ? ('[' . $log['driver'] . '] ' . mb_substr((string)$log['detail'], 0, 120)) : '';
            $item['audit_model'] = '';
            $item['tag_list'] = json_decode((string)($item['tags'] ?? '[]'), true) ?: [];
            $item['tag_text'] = implode(' / ', $item['tag_list']);
            $item['file_base'] = basename((string)$item['path']);   // 存储文件名（标题用 name）
            if ($log && preg_match('/^\[([^\]]+)\]/u', (string)$log['detail'], $mm)) {
                $item['audit_model'] = trim($mm[1]);
            }
            return $item;
        });
        $total = $build()->count();

        // 存储实例名映射（列表展示用）
        $storages = [];
        foreach (Db::name('storage_configs')->field('id,name,driver')->select()->toArray() as $r) {
            $storages[(int)$r['id']] = $r['name'] . '（' . $r['driver'] . '）';
        }
        $ulPage   = max(1, (int)$this->request->param('ul_page', 1));
        $ulResult = (string)$this->request->param('ul_result', '');
        $ulKw     = trim((string)$this->request->param('ul_kw', ''));
        $ulQ = Db::name('upload_logs');
        if ($ulResult !== '') { $ulQ->where('result', (int)$ulResult); }
        if ($ulKw !== '') { $ulQ->whereLike('reason', '%' . $ulKw . '%'); }
        $ulSize = (int)$this->request->param('ul_size', 20);
        if (!in_array($ulSize, [20, 50, 100, 200], true)) { $ulSize = 20; }
        $ulTotal = (clone $ulQ)->count();
        $uploadLogs = $ulQ->order('id', 'desc')->page($ulPage, $ulSize)->select()->toArray();


        return $this->adminView('admin/image', [
            'page'     => 'image',
            'list'     => $list,
            'kw'       => $kw,
            'ufilter'  => $ufilter,
            'tag'      => $tag,
            'sid'      => $sid,
            'audit'    => $audit,
            'status'   => $status,
            'dfrom'    => $dfrom,
            'dto' => $dto, 'smin' => $smin, 'smax' => $smax, 'public' => $public,
            'thumb' => $thumb,
            'thumb_missing' => \app\common\service\ThumbService::missingCount(),
            'thumb_enabled' => \app\common\service\ThumbService::enabled(),
            'storages' => $storages,
            'page_no'  => $page,
            'per_page' => $size,
            'upload_logs' => $uploadLogs,
            'ul_total'    => $ulTotal, 'ul_page' => $ulPage,
            'ul_pages'    => (int)ceil($ulTotal / $ulSize) ?: 1,
            'ul_size'     => $ulSize,
            'ul_result'   => $ulResult, 'ul_kw' => $ulKw,
            'qs'       => http_build_query([
                'kw' => $kw, 'ufilter' => $ufilter, 'tag' => $tag, 'sid' => $sid,
                'audit' => $audit, 'status' => $status, 'public' => $public,
                'dfrom' => $dfrom, 'dto' => $dto, 'smin' => $smin, 'smax' => $smax,
                'thumb' => $thumb,
                'per_page' => $size,
            ]),
            'total'    => $total,
            'pages'    => (int)ceil($total / $size) ?: 1,
        ]);
    }

    /** 批量操作：action=freeze/unfreeze/delete，ids 逗号分隔 */
    public function batch()
    {
        $action = (string)$this->request->post('action', '');
        $ids    = array_filter(array_map('intval', explode(',', (string)$this->request->post('ids', ''))));

        if (!$ids || !in_array($action, ['freeze', 'unfreeze', 'delete', 'audit_pass', 'audit_reject', 'reaudit', 'public', 'private', 'regen_thumb'], true)) {
            return json(['status' => false, 'message' => '参数错误']);
        }

        // 重建缩略图要读原图并解码，单张可达数秒、数百 MB 内存，限制单次批量上限
        $thumbCapped = false;
        if ($action === 'regen_thumb' && count($ids) > 10) {
            $ids = array_slice($ids, 0, 10);
            $thumbCapped = true;
        }

        $count = 0;
        $reauditOk = 0;
        $reauditFail = 0;
        $thumbOk = 0;
        $thumbFail = 0;
        $thumbReasons = [];
        $fileFail = 0;
        foreach ($ids as $id) {
            $image = Image::find($id);
            if (!$image) { continue; }
            // 重建缩略图：读原图 → 按站点设置缩放 → 落 public/i/thumbs/
            if ($action === 'regen_thumb') {
                @set_time_limit(0);
                $reason = '';
                if (\app\common\service\ThumbService::rebuild($image, $reason)) {
                    $thumbOk++;
                } else {
                    $thumbFail++;
                    $reason = $reason ?: \app\common\service\ThumbService::E_EXCEPTION;
                    $thumbReasons[$reason] = ($thumbReasons[$reason] ?? 0) + 1;
                }
                $count++;
                continue;
            }
            if ($action === 'reaudit') {
                // 调用审核模型重新审：会重新写审核态、评分、清洗出的标题与标签
                @set_time_limit(0);
                $tmpFile = null;
                $localLink = public_path() . 'i' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$image->path);
                try {
                    if (is_file($localLink)) {
                        $tmpFile = $localLink;
                    } else {
                        $content = \app\common\service\storage\StorageManager::driver((int)$image->storage_id)
                            ->getContent((string)$image->path);
                        if ($content === null || $content === '') {
                            $reauditFail++;
                            continue;
                        }
                        $tmpFile = tempnam(sys_get_temp_dir(), 'reaudit_');
                        file_put_contents($tmpFile, $content);
                    }
                    $mime = trim((string)($image->mime ?? '')) ?: 'image/jpeg';
                    \app\common\service\AuditService::audit($image, $tmpFile, $mime);
                    $reauditOk++;
                } catch (\Throwable $e) {
                    $reauditFail++;
                } finally {
                    if ($tmpFile !== null && $tmpFile !== $localLink && is_file($tmpFile)) {
                        @unlink($tmpFile);
                    }
                }
                $count++;
                continue;
            }
            if ($action === 'audit_reject') {
                // 人工批量拒绝：审核态置拒绝；是否冻结由「拒绝后处置」决定
                $keepFrozen = true;
                $rejectAction = (string)Setting::get('audit_reject_action', 'freeze');
                if ($rejectAction === 'only_mark') {
                    $keepFrozen = false;
                }
                $upd = [
                    'audit_status' => Image::AUDIT_REJECT,
                    'audit_score'  => 0,
                    'audit_time'   => time(),
                    'update_time'  => time(),
                ];
                if ($keepFrozen) {
                    $upd['status'] = Image::ST_FROZEN;
                }
                $image->save($upd);
            } elseif ($action === 'audit_pass') {
                // 人工批量通过：审核态置通过 + 写入白名单（同类图下次直接放行）
                \app\common\service\ApprovedFingerprintService::add($image, (string)$image->name);
                $image->save([
                    'audit_status' => Image::AUDIT_PASS,
                    'audit_score'  => 100,
                    'audit_time'   => time(),
                    'update_time'  => time(),
                ]);
            } elseif ($action === 'public' || $action === 'private') {
                // 公开/私密：只改可见性，不动审核结论与冻结状态
                $image->save([
                    'is_public'   => $action === 'public' ? 1 : 0,
                    'update_time' => time(),
                ]);
            } elseif ($action === 'delete') {
                $image->save(['status' => Image::ST_DELETED, 'delete_time' => time()]);
                if ((int)$image->user_id > 0) {
                    Db::name('users')->where('id', $image->user_id)
                        ->update(['quota_used' => Db::raw('GREATEST(0, quota_used - ' . (int)$image->size . ')')]);
                }
                $freedB = 0;
                if (!$this->purgeFiles($image, $freedB)) { $fileFail++; }
                if ((int)$image->user_id > 0 && $freedB > 0) {
                    Db::name('users')->where('id', (int)$image->user_id)
                        ->update(['quota_used' => Db::raw('GREATEST(0, quota_used - ' . $freedB . ')')]);
                }
            } else {
                $image->save(['status' => $action === 'freeze' ? Image::ST_FROZEN : Image::ST_NORMAL, 'update_time' => time()]);
            }
            $count++;
        }

        if ($action === 'reaudit') {
            return json(['status' => true, 'message' => "已重新审核 {$reauditOk} 张（失败 {$reauditFail}）"]);
        }
        if ($action === 'regen_thumb') {
            $msg = "已重建缩略图 {$thumbOk} 张";
            if ($thumbFail > 0) {
                $parts = [];
                foreach ($thumbReasons as $r => $n) {
                    $parts[] = \app\common\service\ThumbService::reasonText((string)$r) . " {$n} 张";
                }
                $msg .= "，失败 {$thumbFail} 张（" . implode('；', $parts) . "）";
            }
            if ($thumbCapped) {
                $msg .= '。单次最多处理 10 张，请分批继续';
            }
            return json(['status' => true, 'message' => $msg]);
        }
        $label = ['freeze' => '冻结', 'unfreeze' => '解冻', 'delete' => '删除', 'audit_pass' => '审核通过', 'audit_reject' => '审核拒绝', 'public' => '设为公开', 'private' => '设为私密'][$action];
        $msg = "已{$label} {$count} 张";
        if ($action === 'delete' && $fileFail > 0) {
            $msg .= "（其中 {$fileFail} 张的存储文件删除失败，存储实例可能不可用）";
        }
        return json(['status' => true, 'message' => $msg]);
    }

    /** 扫描孤立文件（存储上存在但数据库无有效引用） */
    public function orphanScan()
    {
        $result = $this->scanOrphans();
        return json(['status' => true, 'data' => $result]);
    }

    /** 删除孤立文件（保护：1 小时内创建的文件跳过，防误删进行中的上传） */
    public function orphanPurge()
    {
        $scan = $this->scanOrphans();
        $deleted = 0;
        $failed  = 0;
        $protect = time() - 3600;

        foreach ($scan['details'] as $d) {
            if ($d['count'] === 0) {
                continue;
            }
            // storage_id=0：本地缩略图孤儿，直接删物理文件
            if ((int)$d['storage_id'] === 0) {
                foreach ($d['files'] as $f) {
                    if ($f['mtime'] > $protect) {
                        continue; // 新文件保护
                    }
                    if (!empty($f['abs']) && @unlink($f['abs'])) {
                        $deleted++;
                    } else {
                        $failed++;
                    }
                }
                continue;
            }
            try {
                $driver = \app\common\service\storage\StorageManager::driver($d['storage_id']);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($d['files'] as $f) {
                if ($f['mtime'] > $protect) {
                    continue; // 新文件保护
                }
                if ($driver->delete($f['path'])) {
                    $deleted++;
                } else {
                    $failed++;
                }
            }
        }
        $msg = "已清理 {$deleted} 个孤立文件";
        if ($failed > 0) {
            $msg .= "，{$failed} 个删除失败";
        }
        return json(['status' => true, 'message' => $msg]);
    }

    /** 扫描核心：按存储实例对比 DB 引用 */
    protected function scanOrphans(): array
    {
        $storages = Db::name('storage_configs')->where('status', 1)->select()->toArray();
        $details = [];
        $total = 0;

        foreach ($storages as $s) {
            try {
                $driver = \app\common\service\storage\StorageManager::driver((int)$s['id']);
                $files = $driver->listFiles();
            } catch (\Throwable $e) {
                $details[] = [
                    'storage_id' => (int)$s['id'], 'storage_name' => $s['name'],
                    'driver' => $s['driver'], 'count' => 0, 'files' => [],
                    'error' => $e->getMessage(),
                ];
                continue;
            }

            $refPaths = Db::name('images')
                ->where('storage_id', (int)$s['id'])
                ->where('status', '>', 0)
                ->column('path');
            $refSet = array_flip($refPaths ?: []);

            $orphans = [];
            foreach ($files as $f) {
                if (!isset($refSet[$f['path']])) {
                    $orphans[] = $f;
                }
            }
            $total += count($orphans);
            $details[] = [
                'storage_id' => (int)$s['id'],
                'storage_name' => $s['name'],
                'driver' => $s['driver'],
                'count' => count($orphans),
                'files' => array_slice($orphans, 0, 200), // 样本上限
            ];
        }

        // 本地缩略图孤儿：public/i/thumbs 下没有任何有效图片引用的 .webp
        // （存储侧清理管不到这里，前台/API 删除曾漏删缩略图，会导致文件长期残留）
        $thumbRoot = public_path() . 'i' . DIRECTORY_SEPARATOR . 'thumbs';
        if (is_dir($thumbRoot)) {
            $refThumbs = Db::name('images')
                ->where('status', '>', 0)
                ->where('thumb_path', '<>', '')
                ->column('thumb_path');
            $refSet = [];
            foreach ($refThumbs ?: [] as $tp) {
                $refSet[ltrim(str_replace('\\', '/', (string)$tp), '/')] = true;
            }
            $orphanThumbs = [];
            try {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($thumbRoot, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($it as $file) {
                    if (!$file->isFile() || strtolower($file->getExtension()) !== 'webp') {
                        continue;
                    }
                    $abs = str_replace('\\', '/', $file->getPathname());
                    $rel = 'thumbs/' . ltrim(substr($abs, strlen(str_replace('\\', '/', $thumbRoot))), '/');
                    if (!isset($refSet[$rel])) {
                        $orphanThumbs[] = [
                            'path'  => $rel,
                            'abs'   => $abs,
                            'mtime' => $file->getMTime(),
                            'size'  => $file->getSize(),
                        ];
                    }
                }
            } catch (\Throwable $e) {
                // 目录不可读则跳过，不影响存储侧扫描
            }
            $total += count($orphanThumbs);
            $details[] = [
                'storage_id'   => 0,
                'storage_name' => '本地缩略图',
                'driver'       => 'local',
                'count'        => count($orphanThumbs),
                'files'        => array_slice($orphanThumbs, 0, 200),
            ];
        }

        return ['total' => $total, 'details' => $details];
    }

    /** 按当前筛选导出 CSV */
    public function export()
    {
        $kw      = trim((string)$this->request->param('kw', ''));
        $ufilter = trim((string)$this->request->param('ufilter', ''));
        $sid     = (int)$this->request->param('sid', 0);
        $audit  = (string)$this->request->param('audit', '');
        $status = (string)$this->request->param('status', '');
        $dfrom  = (string)$this->request->param('dfrom', '');
        $dto    = (string)$this->request->param('dto', '');
        $tag    = trim((string)$this->request->param('tag', ''));
        $public = (string)$this->request->param('public', '');
        $smin   = (int)$this->request->param('smin', 0);
        $smax   = (int)$this->request->param('smax', 0);
        $thumb  = (string)$this->request->param('thumb', '');

        $q = Image::where('status', '>', 0);
        // 与列表口径一致：关键字同时匹配标题与存储路径
        if ($kw !== '') {
            $q->where(function ($qq) use ($kw) {
                $qq->where('name', 'like', '%' . $kw . '%')
                   ->whereOr('path', 'like', '%' . $kw . '%');
            });
        }
        if ($ufilter !== '') {
            if ($ufilter === '游客' || strtolower($ufilter) === 'guest') {
                $q->where('user_id', 0);
            } elseif (ctype_digit($ufilter)) {
                $q->where('user_id', (int)$ufilter);
            } else {
                $uids = \think\facade\Db::name('users')
                    ->where('email', 'like', '%' . $ufilter . '%')
                    ->whereOr('nickname', 'like', '%' . $ufilter . '%')
                    ->column('id');
                $q->whereIn('user_id', $uids ?: [0]);
            }
        }
        if ($sid > 0)       { $q->where('storage_id', $sid); }
        if ($tag !== '')    { $q->where('tags', 'like', '%"' . $tag . '"%'); }
        if ($public !== '') { $q->where('is_public', (int)$public); }
        if ($smin > 0)      { $q->where('size', '>=', $smin * 1024); }
        if ($smax > 0)      { $q->where('size', '<=', $smax * 1024); }
        if ($thumb === '1') {
            $q->whereRaw("thumb_path IS NOT NULL AND thumb_path <> ''");
        } elseif ($thumb === '0') {
            $q->whereRaw("(thumb_path IS NULL OR thumb_path = '')");
        }
        if ($audit !== '')  { $q->where('audit_status', (int)$audit); }
        if ($status !== '') { $q->where('status', (int)$status); }
        if ($dfrom !== '')  { $q->where('create_time', '>=', strtotime($dfrom . ' 00:00:00')); }
        if ($dto !== '')    { $q->where('create_time', '<=', strtotime($dto . ' 23:59:59')); }

        $storages = [];
        foreach (Db::name('storage_configs')->field('id,name,driver')->select()->toArray() as $r) {
            $storages[(int)$r['id']] = $r['name'] . '（' . $r['driver'] . '）';
        }

        $rows = $q->order('id', 'desc')->limit(5000)->select();
        $domain = request()->domain();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="images_' . date('Ymd_His') . '.csv"');
        header('Cache-Control: no-store');
        // BOM 保证 Excel 中文不乱码
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', '文件名', '外链URL', '存储路径', '用户ID', '大小(字节)', '存储实例', '审核状态', '状态', 'IP', '上传时间']);
        $auditMap  = [0 => '待审', 1 => '通过', 2 => '拒绝', 3 => '人工复审'];
        $statusMap = [1 => '正常', 2 => '冻结'];

        foreach ($rows as $img) {
            fputcsv($out, [
                (int)$img->id,
                (string)$img->name,
                $domain . '/i/' . $img->path,
                (string)$img->path,
                (int)$img->user_id,
                (int)$img->size,
                $storages[(int)$img->storage_id] ?? '-',
                $auditMap[(int)$img->audit_status] ?? '-',
                $statusMap[(int)$img->status] ?? '-',
                (string)$img->ip,
                date('Y-m-d H:i:s', ts($img->create_time)),
            ]);
        }
        fclose($out);
        exit;
    }

    /** 冻结 / 解冻（外链即断） */
    /** 编辑图片：标题 / 标签 / 审核状态 一次保存 */
    public function update(int $id)
    {
        $img = Image::find($id);
        if (!$img) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        $title = trim((string)$this->request->post('title', ''));
        $tags  = trim((string)$this->request->post('tags', ''));
        $audit = (int)$this->request->post('audit_status', -1);

        Db::startTrans();
        try {
            $data = ['update_time' => time()];
            if ($title !== '') {
                $data['name'] = mb_substr($title, 0, 120);
            }
            if (in_array($audit, [0, 1, 2, 3], true)) {
                $data['audit_status'] = $audit;
            }
            Db::name('images')->where('id', $id)->update($data);

            // 标签：整组替换（清空旧关联，重新挂载）
            if ($tags !== '') {
                Db::name('image_tags')->where('image_id', $id)->delete();
                $list = \app\common\service\TagService::parse($tags, 12);
                if ($list) {
                    \app\common\service\TagService::attach($id, $list, 'user');
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            return json(['status' => false, 'message' => '保存失败：' . $e->getMessage()]);
        }
        return json(['status' => true, 'message' => '已保存（标题/标签/审核状态）']);
    }

    /** 人工复审：通过（恢复为正常审核状态） */
    public function approve(int $id)
    {
        $img = Image::find($id);
        if (!$img) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        Db::name('images')->where('id', $id)->update([
            'audit_status' => 1, 'status' => 1, 'update_time' => time(),
        ]);
        return json(['status' => true, 'message' => '已通过人工复审']);
    }

    /** 人工复审：驳回（拒绝 + 冻结，外链失效） */
    public function reject(int $id)
    {
        $img = Image::find($id);
        if (!$img) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        Db::name('images')->where('id', $id)->update([
            'audit_status' => 2, 'status' => 2, 'is_public' => 0, 'update_time' => time(),
        ]);
        return json(['status' => true, 'message' => '已驳回并冻结该图']);
    }

    /** 切换公开 / 私密（公开时若审核未通过或已冻结，一并放行） */
    public function togglePublic(int $id)
    {
        $img = \think\facade\Db::name('images')->where('id', $id)->find();
        if (!$img) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        $toPublic = (int)$img['is_public'] !== 1;
        $update = ['is_public' => $toPublic ? 1 : 0, 'update_time' => time()];
        $notes = [];

        if ($toPublic) {
            if ((int)$img['status'] !== 1) {
                $update['status'] = 1;
                $notes[] = '已解冻';
            }
            if ((int)$img['audit_status'] !== 1) {
                $update['audit_status'] = 1;
                $notes[] = '审核置为通过（管理员背书）';
            }
        }

        \think\facade\Db::name('images')->where('id', $id)->update($update);

        $msg = $toPublic ? '已设为公开' : '已设为私密';
        if ($notes) {
            $msg .= '（' . implode('，', $notes) . '）';
        }
        return json(['status' => true, 'message' => $msg, 'is_public' => $toPublic ? 1 : 0]);
    }

    public function toggle(int $id)
    {
        $image = Image::find($id);
        if (!$image) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        $new = (int)$image->status === Image::ST_NORMAL ? Image::ST_FROZEN : Image::ST_NORMAL;
        $image->save(['status' => $new, 'update_time' => time()]);
        return json(['status' => true, 'message' => $new === Image::ST_FROZEN ? '已冻结（外链已断）' : '已解冻']);
    }

    /** 软删除 */
    /** 解除标签关联并回退使用次数（删除图片时调用，避免标签统计虚高） */
    private function detachTags(int $imageId): void
    {
        try {
            $tagIds = Db::name('image_tags')->where('image_id', $imageId)->column('tag_id');
            if (!$tagIds) {
                return;
            }
            Db::name('image_tags')->where('image_id', $imageId)->delete();
            foreach (array_unique(array_map('intval', $tagIds)) as $tid) {
                Db::name('tags')->where('id', $tid)->where('use_count', '>', 0)->dec('use_count')->update();
            }
        } catch (\Throwable $e) {
        }
    }

    /** 删除原图（存储实例）+ 本地缩略图，两处删除入口共用 */
    private function purgeFiles(Image $image, int &$freed = 0): bool
    {
        $this->detachTags((int)$image->id);
        // 原图 / 本地副本 / 缩略图 三类文件统一由 ImagePurgeService 清理
        return \app\common\service\ImagePurgeService::purge($image, $freed);
    }

    public function delete(int $id)
    {
        $image = Image::find($id);
        if (!$image) {
            return json(['status' => false, 'message' => '图片不存在']);
        }
        $image->save(['status' => Image::ST_DELETED, 'delete_time' => time()]);
        if ((int)$image->user_id > 0) {
            Db::name('users')->where('id', $image->user_id)
                ->update(['quota_used' => Db::raw('GREATEST(0, quota_used - ' . (int)$image->size . ')')]);
        }
        // 同步删除存储文件 + 本地缩略图
        $freedB = 0;
        $ok = $this->purgeFiles($image, $freedB);
        if ((int)$image->user_id > 0 && $freedB > 0) {
            Db::name('users')->where('id', (int)$image->user_id)
                ->update(['quota_used' => Db::raw('GREATEST(0, quota_used - ' . $freedB . ')')]);
        }
        return json(['status' => true, 'message' => $ok ? '已删除（含原图与缩略图）' : '记录已删除，但存储文件删除失败（存储实例可能不可用）']);
    }

    /** 上传日志：删除单条 */
    public function uploadLogDelete(int $id)
    {
        Db::name('upload_logs')->where('id', $id)->delete();
        return json(['status' => true, 'message' => '已删除该条日志']);
    }

    /** 上传日志：批量删除 */
    public function uploadLogBatch()
    {
        $ids = array_filter(array_map('intval', explode(',', (string)$this->request->post('ids', ''))));
        if (!$ids) {
            return json(['status' => false, 'message' => '未选择记录']);
        }
        $n = Db::name('upload_logs')->whereIn('id', $ids)->delete();
        return json(['status' => true, 'message' => "已删除 {$n} 条"]);
    }

    /** 上传日志：清空 */
    public function uploadLogClear()
    {
        $n = Db::name('upload_logs')->where('id', '>', 0)->delete();
        return json(['status' => true, 'message' => "已清空上传日志（{$n} 条）"]);
    }
}
