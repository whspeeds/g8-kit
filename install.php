<?php
require '/home/soracom1/wp.sora.ai.in/wp-load.php';

global $wpdb;
$tmp = __DIR__ . '/files';
$a = $argv[1] ?? ''; $_REQUEST['slugs'] = $argv[2] ?? '';
function out($x){ echo json_encode($x); exit; }

if ($a === 'info') {
    $slugs = explode(',', $_REQUEST['slugs'] ?? '');
    $exist = [];
    foreach ($slugs as $s) {
        $r = $wpdb->get_results($wpdb->prepare("SELECT ID,post_status,post_name FROM {$wpdb->posts} WHERE post_name=%s AND post_type IN ('post','attachment')", $s));
        $exist[$s] = $r;
    }
    $users = [];
    foreach ([2,3] as $u) { $x = get_userdata($u); $users[$u] = $x ? $x->user_login : null; }
    $terms = [];
    foreach ([9,39,49,51] as $t) { $x = get_term($t,'category'); $terms[$t] = $x && !is_wp_error($x) ? $x->name.'/'.$x->slug : null; }
    // sample meta keys from a recent future/publish post
    $sample = $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_status IN ('future','publish') ORDER BY ID DESC LIMIT 1");
    $mk = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d", $sample));
    $up = wp_upload_dir();
    out(['ok'=>1,'tz'=>wp_timezone_string(),'now'=>current_time('mysql'),'now_gmt'=>current_time('mysql',true),
         'siteurl'=>get_option('siteurl'),'home'=>get_option('home'),'exist'=>$exist,'users'=>$users,'terms'=>$terms,
         'sample_id'=>(int)$sample,'sample_meta_keys'=>$mk,'uploads_path'=>$up['path'],'uploads_url'=>$up['url'],
         'pll'=>function_exists('pll_set_post_language')]);
}
if ($a === 'upreset') { $f=basename($_REQUEST['f']??''); file_put_contents("$tmp/$f",''); out(['ok'=>1,'f'=>$f]); }
if ($a === 'upchunk') {
    $f=basename($_REQUEST['f']??'');
    $d=base64_decode(str_replace(["\r","\n",' '],'',$_POST['d']??''),true);
    if($d===false) out(['ok'=>0,'err'=>'b64']);
    file_put_contents("$tmp/$f",$d,FILE_APPEND);
    out(['ok'=>1,'f'=>$f,'size'=>filesize("$tmp/$f")]);
}
if ($a === 'tmpmd5') {
    $res=[];
    foreach(explode(',',$_REQUEST['files']??'') as $f){$f=basename($f);$p="$tmp/$f";
        $res[$f]=file_exists($p)?['md5'=>md5_file($p),'size'=>filesize($p)]:null;}
    out(['ok'=>1,'files'=>$res]);
}
if ($a === 'install') {
    $man = json_decode(file_get_contents("$tmp/manifest.json"), true);
    if (!$man) out(['ok'=>0,'err'=>'manifest']);
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $report = []; $ids = [];
    foreach ($man as $art) {
        $r = ['code'=>$art['code'],'slug'=>$art['slug']];
        $dupe = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_name=%s AND post_type='post'", $art['slug']));
        if ($dupe) { $r['err']='slug taken by '.$dupe; $report[]=$r; continue; }
        // media
        $urls = []; $featId = 0; $attIds = [];
        foreach ($art['media'] as $m) {
            $src = "$tmp/".$m['file'];
            if (!file_exists($src) || md5_file($src) !== $m['md5']) { $r['err']='media md5 '.$m['file']; break; }
            $up = wp_upload_dir();
            $destname = wp_unique_filename($up['path'], $m['file']);
            $dest = $up['path'].'/'.$destname;
            copy($src, $dest);
            $aid = wp_insert_attachment(['post_mime_type'=>'image/webp',
                'post_title'=>pathinfo($destname,PATHINFO_FILENAME),'post_status'=>'inherit',
                'post_author'=>(int)$art['author']], $dest);
            $meta = wp_generate_attachment_metadata($aid, $dest);
            wp_update_attachment_metadata($aid, $meta);
            update_post_meta($aid, '_wp_attachment_image_alt', $m['alt']);
            if (function_exists('pll_set_post_language')) pll_set_post_language($aid, $art['lang']);
            $urls[$m['file']] = wp_get_attachment_url($aid);
            $attIds[$m['file']] = (int)$aid;
            if ($m['role']==='featured') $featId = (int)$aid;
            $r['media'][] = ['file'=>$m['file'],'aid'=>(int)$aid,'url'=>$urls[$m['file']],
                             'md5'=>md5_file($dest),'w'=>$meta['width']??null,'h'=>$meta['height']??null];
        }
        if (!empty($r['err'])) { $report[]=$r; continue; }
        // candidate body
        $body = file_get_contents("$tmp/".$art['body_file']);
        if (md5($body) !== $art['body_md5']) { $r['err']='body md5'; $report[]=$r; continue; }
        foreach ($art['media'] as $m) {
            if ($m['role']!=='isi') continue;
            $old = 'src="media/g8/'.$m['file'].'"';
            $n = 0; $body = str_replace($old, 'src="'.$urls[$m['file']].'"', $body, $n);
            if ($n !== 1) { $r['err']='src swap '.$m['file'].' n='.$n; }
        }
        $n=0; $body = str_replace($art['date_old'], $art['date_new'], $body, $n);
        if ($n !== 1) $r['err']='date swap n='.$n;
        if (!empty($r['err'])) { $report[]=$r; continue; }
        $r['cand_md5'] = md5($body); $r['cand_len'] = strlen($body);
        $gmt = gmdate('Y-m-d H:i:s', strtotime($art['slot'].' Asia/Jakarta'));
        $pid = wp_insert_post(wp_slash([
            'post_author'=>(int)$art['author'],'post_date'=>$art['slot'],'post_date_gmt'=>$gmt,
            'post_content'=>$body,'post_title'=>$art['h1'],'post_excerpt'=>$art['desc'],
            'post_status'=>'future','comment_status'=>'open','ping_status'=>'closed',
            'post_name'=>$art['slug'],'post_type'=>'post',
        ]), true);
        if (is_wp_error($pid)) { $r['err']='insert '.$pid->get_error_message(); $report[]=$r; continue; }
        $pid = (int)$pid; $ids[$art['code']] = $pid; $r['id'] = $pid;
        if (function_exists('pll_set_post_language')) pll_set_post_language($pid, $art['lang']);
        wp_set_object_terms($pid, [(int)$art['cat']], 'category', false);
        set_post_thumbnail($pid, $featId);
        foreach (['_sseo_title'=>$art['seo'],'_sseo_desc'=>$art['desc'],'_sseo_keyword'=>$art['kw'],
                  'rank_math_title'=>$art['seo'],'rank_math_description'=>$art['desc'],
                  'rank_math_focus_keyword'=>$art['kw']] as $k=>$v) update_post_meta($pid,$k,$v);
        // rewrite content byte-exact via $wpdb (unslash)
        $wpdb->update($wpdb->posts, ['post_content'=>$body], ['ID'=>$pid]);
        clean_post_cache($pid);
        $r['db_md5'] = md5($wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID=%d",$pid)));
        $report[] = $r;
    }
    // pairing
    $pairs = [];
    foreach ($man as $art) {
        if (isset($ids[$art['code']], $ids[$art['pair']]) && $art['lang']==='id') {
            if (function_exists('pll_save_post_translations'))
                pll_save_post_translations(['id'=>$ids[$art['code']],'en'=>$ids[$art['pair']]]);
            $pairs[] = [$art['code'],$ids[$art['code']],$art['pair'],$ids[$art['pair']]];
        }
    }
    out(['ok'=>1,'ids'=>$ids,'pairs'=>$pairs,'report'=>$report]);
}
if ($a === 'verify') {
    $man = json_decode(file_get_contents("$tmp/manifest.json"), true);
    $res = [];
    foreach ($man as $art) {
        $p = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE post_name=%s AND post_type='post' ORDER BY ID DESC LIMIT 1",$art['slug']));
        if (!$p) { $res[]=['code'=>$art['code'],'missing'=>1]; continue; }
        $id = (int)$p->ID;
        $meta = [];
        foreach (['_sseo_title','_sseo_desc','_sseo_keyword','rank_math_title','rank_math_description','rank_math_focus_keyword','_thumbnail_id'] as $k)
            $meta[$k] = get_post_meta($id,$k,true);
        $thumb = (int)get_post_thumbnail_id($id);
        $cron = wp_next_scheduled('publish_future_post', [$id]);
        $res[] = ['code'=>$art['code'],'id'=>$id,'slug'=>$p->post_name,'status'=>$p->post_status,
            'author'=>(int)$p->post_author,'date'=>$p->post_date,'date_gmt'=>$p->post_date_gmt,
            'title'=>$p->post_title,'excerpt_ok'=>$p->post_excerpt===$art['desc'],
            'comment'=>$p->comment_status,'md5'=>md5($p->post_content),'len'=>strlen($p->post_content),
            'lang'=>function_exists('pll_get_post_language')?pll_get_post_language($id):null,
            'translations'=>function_exists('pll_get_post_translations')?pll_get_post_translations($id):null,
            'cats'=>wp_get_object_terms($id,'category',['fields'=>'ids']),
            'meta'=>$meta,'thumb_url'=>$thumb?wp_get_attachment_url($thumb):null,
            'thumb_alt'=>$thumb?get_post_meta($thumb,'_wp_attachment_image_alt',true):null,
            'cron_publish_future'=>$cron?gmdate('Y-m-d H:i:s',$cron).'Z':null,
            'permalink'=>get_permalink($id),
            'src_rel_count'=>substr_count($p->post_content,'src="media/g8/'),
            'date_new_count'=>substr_count($p->post_content,$art['date_new'])];
    }
    out(['ok'=>1,'posts'=>$res]);
}
if ($a === 'cleanup') {
    $n=0; foreach (glob("$tmp/*")?:[] as $f){unlink($f);$n++;} @rmdir($tmp);
    out(['ok'=>1,'removed'=>$n]);
}
out(['ok'=>0,'err'=>'unknown']);
