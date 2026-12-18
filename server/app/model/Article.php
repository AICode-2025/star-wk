<?php
declare(strict_types=1);

namespace app\model;

use think\Model;

/**
 * 资讯文章与周报模型（独立 article 表）。
 */
class Article extends Model
{
    protected $table = 'article';
    protected $pk = 'article_id';
    protected $json = ['tags'];
    protected $jsonAssoc = true;
}
