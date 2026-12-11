<?php
declare (strict_types = 1);

namespace app\common\service;

use app\common\model\Image;
use app\common\service\storage\StorageManager;

/**
 * 图片物理文件清理
 *
 * 一张图涉及三类物理文件，删除时必须一起清掉，否则会留孤儿：
 *   1. 存储上的原图（WebDAV / 本地驱动）
 *   2. 本地外链副本 public/i/{path}（img_local_link 开启时才有）
 *   3. 缩略图 public/i/{thumb_path}
 *
 * 后台批量删除、后台单张删除、前台用户删除、API 删除都走这里，避免各写一遍漏一处。
 */
class ImagePurgeService
{
    /**
     * 删除图片关联的全部物理文件
     * @param int|null $freed 输出：本地释放的字节数（不含存储侧）
     * @return bool 存储原图是否删除成功；本地文件失败不影响返回值
     */
    public static function purge(Image $image, ?int &$freed = null): bool
    {
        $freed = 0;
        $storageOk = true;

        try {
            $r = StorageManager::driver((int)$image->storage_id)->delete((string)$image->path);
            if ($r === false) {
                $storageOk = false;
            }
        } catch (\Throwable $e) {
            $storageOk = false;
        }

        // 本地外链副本：public/i 是软链时绝不能删，否则会删掉网盘上的原图
        if (!is_link(public_path() . 'i')) {
            $link = public_path() . 'i' . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, ltrim((string)$image->path, '/'));
            if (is_file($link)) {
                $freed += (int)@filesize($link);
                @unlink($link);
            }
        }

        $freed += self::removeThumb($image);

        return $storageOk;
    }

    /**
     * 只删缩略图文件（记录保留，用于清理）
     * @return int 释放的字节数
     */
    public static function removeThumb(Image $image): int
    {
        $thumb = trim((string)($image->thumb_path ?? ''));
        if ($thumb === '') {
            return 0;
        }
        $abs = public_path() . 'i' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, ltrim($thumb, '/'));
        if (!is_file($abs)) {
            return 0;
        }
        $size = (int)@filesize($abs);
        @unlink($abs);
        return $size;
    }
}
