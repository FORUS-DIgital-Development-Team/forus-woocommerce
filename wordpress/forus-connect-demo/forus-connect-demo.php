<?php
/**
 * Plugin Name: FORUS Connect merchandise orders
 * Description: Isolated, unpaid Connect orders on the existing FORUS demonstration shop.
 * Version: 1.3.0
 * Requires PHP: 8.1
 */
namespace Forus\ConnectDemo;
defined('ABSPATH') || exit;
const KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEAomw7C68MKp3BsBq1Rky8
mFo0IMu9Ii6N9pLFUnRrCt+5TH8SBMPnhjcsSyymD7VSQTCTNXKRPbErRAFMfX2t
47Ex5Avv4EfNdDitEfIASdcmIC4mEtr30Xc+rYokpMFVGszqGHvvquemoCE+JZtW
/CO0VQ1TB7BIIBflqiDlp3CJCt6lNxEC3a9UNj+MEhRFMj2I7EjCqfnIpqg8TA3w
rgsYH5ieyz7+s4WwkV8bayDzvdm519lrgjUB7uT2WocZJkRFS/d5xL2zlQBduijw
4FAPRl2IVmUkTT3EXMQLVonD41HsX9USXk6PePw0UjzPQUKl5FW8H77Rr1n/tXbu
kAmYnjdrlJlsFKnWcJhwSn/CQj4Zpuumemk66njcoaAKu/goetEdoo5ohhxyRcEz
AYvzrXiJYuCBADKlyOABUqKG2H6I/ZR9BBplAGfeUhkgX02l5+pEgulXm5ynRA5h
CbPWqkD2cSZADkn1py3yZn3VQ7h4CVF3ZHktnevSyYfVAgMBAAE=
-----END PUBLIC KEY-----
PEM;
// Presentation only. Never a gateway, payment instruction or balance.
const DEMO_WALLETS = ['eZAR','MHX'];
const CODES = ['MUG','TEE','HOODIE','CAP','BOTTLE','TOTE'];
const LABELS = [
    'received'=>'Received', 'packing'=>'Packing', 'ready'=>'Ready for collection',
    'collected'=>'Collected', 'transit'=>'In transit', 'delivered'=>'Delivered', 'cancelled'=>'Cancelled'
];
add_action('before_woocommerce_init', function(){
    if(class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil'))
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables',__FILE__,true);
});

function enabled() {
    return function_exists('forus_merch_demo_active') && forus_merch_demo_active()
        && function_exists('wc_get_orders') && get_post_status_object('wc-forus-demo')
        && 'yes'===get_option('woocommerce_custom_orders_table_enabled')
        && 'ZAR'===get_woocommerce_currency() && !wc_tax_enabled()
        && 'no'===(get_option('woocommerce_forus_settings')['enabled']??'')
        && (!defined('FORUS_MUG_LIVE_CHECKOUT') || !FORUS_MUG_LIVE_CHECKOUT);
}
function auth($r) {
    if (!enabled() || !function_exists('openssl_verify') || strlen($r->get_body())>8192) return false;
    $time=$r->get_header('x-forus-time');
    $sig=base64_decode((string)$r->get_header('x-forus-signature'),true);
    if(!$sig || !preg_match('/^[0-9]{10}$/D',(string)$time) || abs(time()-(int)$time)>90)return false;
    $bytes="forus-connect-demo-v1\n".$time."\n".$r->get_body();
    return openssl_verify($bytes,$sig,KEY,OPENSSL_ALGO_SHA256)===1;
}
function blocked($code=409) {
    return new \WP_Error('forus_demo_hold','This demo order needs a fresh review.',['status'=>$code]);
}
function envelope($data) {
    return new \WP_REST_Response(['mode'=>'demo','dispatch'=>false,'paid'=>false]+$data,200,
        ['Cache-Control'=>'private, no-store']);
}
function catalogue() {
    $products=[];
    foreach(CODES as $code){
        $base='FORUS-'.$code.'-001';
        $parent=wc_get_product(wc_get_product_id_by_sku($base));
        if(!$parent || $parent->get_sku()!==$base || !$parent->is_visible() ||
           $parent->get_status()!=='publish'||$parent->get_meta('_forus_merch_catalog')!=='yes'||
           post_password_required($parent->get_id()))continue;
        $clothing=in_array($code,['TEE','HOODIE'],true);
        if(!$parent->is_type($clothing?'variable':'simple'))continue;
        foreach($clothing?['S','M','L','XL','2XL']:[''] as $size){
            $sku=$base.($size?'-'.$size:'');
            $p=$size?wc_get_product(wc_get_product_id_by_sku($sku)):$parent;
            if(!$p || $p->get_sku()!==$sku || ($size && (!$p->is_type('variation') ||
                $p->get_parent_id()!==$parent->get_id() || strtoupper($p->get_attribute('size'))!==$size)) ||
                !$p->is_purchasable() || !$p->is_in_stock() || $p->get_status()!=='publish' ||
                !$p->is_virtual() || $p->is_downloadable() || $p->managing_stock() ||
                $p->get_tax_status()!=='none' || $p->is_sold_individually())continue;
            $unit=(int)round(100*(float)$p->get_price());
            if($unit<1 || $unit>1000000) continue;
            $products[$sku]=['product'=>$p,'public'=>['sku'=>$sku,'code'=>$code,'size'=>$size,
                'name'=>wp_strip_all_tags($parent->get_name()),'unit'=>$unit]];
        }
    }
    return $products;
}
function owned($o,$who) {
    return $o instanceof \WC_Order && $o->get_created_via()==='forus-connect-demo'
      && $o->get_meta('_forus_connect_owner')===$who && forus_merch_demo_order($o)
      && $o->has_status('forus-demo') && !$o->is_paid() && !$o->get_transaction_id()
      && !$o->get_date_paid() && $o->get_currency()==='ZAR' && !$o->get_payment_method();
}
function summary($o,$progress=false,$walletView=false) {
    $wallet=$walletView?$o->get_meta('_forus_demo_wallet'):'';
    $preview=in_array($wallet,DEMO_WALLETS,true)?['demoWallet'=>$wallet]:[];
    $changed=$o->get_meta('_forus_connect_changed');
    return $preview + ($progress && $changed ? ['changedAt'=>$changed] : []) + ['ref'=>$o->get_meta('_forus_connect_ref'),'number'=>(string)$o->get_id(),
        'at'=>gmdate('c',$o->get_date_created()->getTimestamp()),
        'method'=>$o->get_meta('_forus_connect_method'),'stage'=>$o->get_meta('_forus_connect_stage'),
        'lines'=>$o->get_meta('_forus_connect_lines'),'total'=>(int)round(100*(float)$o->get_total())];
}
function history($who,$progress=false,$walletView=false) {
    $found=wc_get_orders(['type'=>'shop_order','status'=>'wc-forus-demo','limit'=>21,
      'orderby'=>'date','order'=>'DESC','meta_query'=>[['key'=>'_forus_connect_owner','value'=>$who]]]);
    $result=[];
    foreach($found as $o)if(owned($o,$who))$result[]=summary($o,$progress,$walletView);
    return envelope(['orders'=>array_slice($result,0,20),'more'=>count($result)>20]);
}
// The same order lock is used for shop actions and customer cancellation.
// Never use a sequential order number alone as a public lookup key.
function receipt($in,$who,$cancel) {
    global $wpdb;
    $ref=$in['ref']??'';
    if(!is_string($ref)||!preg_match('/^[a-f0-9-]{36}$/D',$ref))return blocked(400);
    $slot=get_option('forus_connect_receipt_'.$ref,false);
    if(!is_array($slot)||empty($slot['order']))return blocked(404);
    $id=(int)$slot['order'];
    $lock='fc_order_'.$id;
    if(1!==(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)',$lock)))return blocked(503);
    try{
        $o=wc_get_order($id);
        if(!owned($o,$who)||$o->get_meta('_forus_connect_ref')!==$ref)return blocked(404);
        $current=$o->get_meta('_forus_connect_stage');
        if($cancel && $current!=='cancelled'){
            if(($in['stage']??null)!==$current||!in_array('cancelled',moves($o),true))return blocked(409);
            if(\WC_Data_Store::load('webhook')->search_webhooks(['status'=>'active']))return blocked(503);
            $o->update_meta_data('_forus_connect_stage','cancelled');
            $o->update_meta_data('_forus_connect_changed',gmdate('c'));
            $o->save_meta_data();
            $o->add_order_note('Connect demo · Cancelled by customer · No payment or shipment.',0,false);
            $o=wc_get_order($id);
            if(!owned($o,$who)||$o->get_meta('_forus_connect_stage')!=='cancelled')return blocked(423);
        }
        return envelope(['order'=>summary($o,true,($in['walletView']??false)===true)]);
    }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
}
function place($in,$who) {
    global $wpdb;
    $ref=$in['ref']??'';
    $method=$in['method']??'';
    $lines=$in['lines']??[];
    $campaign=$in['campaign']??null;
    if($campaign!==null && !in_array($campaign,CODES,true))return blocked(400);
    if(!is_string($ref)||!preg_match('/^[a-f0-9-]{36}$/D',$ref)||!in_array($method,['collection','delivery'],true)
        ||!is_array($lines)||!array_is_list($lines)||count($lines)<1||count($lines)>14)return blocked(400);
    $wallet=$in['demoWallet']??null;
    if($in['action']==='placeWalletDemo'){
        if(!in_array($wallet,DEMO_WALLETS,true))return blocked(400);
    }elseif($wallet!==null)return blocked(400);
    // Preserve existing references byte for byte. New references bind the choice too.
    $intent=$campaign===null?[$who,$ref,$method,$lines]:[$who,$ref,$method,$lines,$campaign];
    if($wallet!==null)$intent[]=['demoWallet'=>$wallet];
    $digest=hash('sha256',wp_json_encode($intent));
    $lock='fc_'.substr(hash('sha256',$who),0,48);
    if(1!==(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)',$lock)))return blocked(503);
    try{
        $slot='forus_connect_receipt_'.$ref;
        $prior=get_option($slot,false);
        if($prior!==false){
            if(!is_array($prior)||($prior['digest']??'')!==$digest || empty($prior['order']))return blocked(423);
            $saved=wc_get_order($prior['order']);
            return owned($saved,$who) && $saved->get_meta('_forus_connect_ref')===$ref ?
                envelope(['order'=>summary($saved,false,$wallet!==null)]) : blocked(423);
        }
        if(\WC_Data_Store::load('webhook')->search_webhooks(['status'=>'active']))return blocked(503);
        $cat=catalogue();$items=[];$total=0;$count=0;
        foreach($lines as $line){
            $sku=$line['sku']??'';$qty=$line['qty']??0;
            if(!is_string($sku)||!isset($cat[$sku])||isset($items[$sku])||!is_int($qty)||$qty<1||$qty>10 ||
                $cat[$sku]['public']['unit']!==($line['unit']??null))return blocked();
            $items[$sku]=$cat[$sku]['public']+['qty'=>$qty];
            $count+=$qty;$total+=$qty*$line['unit'];
        }
        if($count>20 || $total<1)return blocked();
        if($campaign!==null&&!in_array($campaign,array_column($items,'code'),true))return blocked();
        // Fence before Woo writes. A crash leaves a hold, never a second order.
        if(!add_option($slot,['digest'=>$digest,'order'=>0],'',false))return blocked(423);
        $o=new \WC_Order();
        $o->set_created_via('forus-connect-demo');
        $o->set_currency('ZAR');
        $o->set_customer_id(0);
        $o->set_status('forus-demo');
        $o->update_meta_data('_forus_merch_demo','yes');
        $o->update_meta_data('_forus_demo_simulated','yes');
        $o->update_meta_data('_forus_connect_owner',$who);
        $o->update_meta_data('_forus_connect_ref',$ref);
        $o->update_meta_data('_forus_connect_lines',array_values($items));
        // This is a navigation label only. Do not emit an ad event or a paid conversion.
        if($campaign!==null)$o->update_meta_data('_forus_connect_campaign','connect-'.strtolower($campaign));
        if($wallet!==null)$o->update_meta_data('_forus_demo_wallet',$wallet);
        $o->update_meta_data('_forus_connect_method',$method);
        $o->update_meta_data('_forus_connect_stage','received');
        foreach($items as $sku=>$row){
            $item=new \WC_Order_Item_Product();
            $item->set_product($cat[$sku]['product']);
            $item->set_quantity($row['qty']);
            if($row['size'])$item->add_meta_data('Size',$row['size'],true);
            $value=wc_format_decimal($row['qty']*$row['unit']/100,2);
            $item->set_subtotal($value);$item->set_total($value);
            $o->add_item($item);
        }
        $o->set_total(wc_format_decimal($total/100,2));
        $oid=$o->save();
        if(!$oid||!owned($o,$who)||!update_option($slot,['digest'=>$digest,'order'=>$oid],false))return blocked(423);
        return envelope(['order'=>summary($o,false,$wallet!==null)]);
    }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
}
add_action('rest_api_init',function(){
    register_rest_route('forus-connect/v1','/merchandise',[
        'methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\auth',
        'callback'=>function($r){
            $in=json_decode($r->get_body(),true);
            $action=$in['action']??'';
            $view=($in['walletView']??false)===true;
            if($action==='list')return envelope(($view?['walletReview'=>'demo-v1']:[])+['products'=>array_values(array_column(catalogue(),'public'))]);
            $who=$in['owner']??'';
            if(!is_string($who)||!preg_match('/^[a-f0-9]{64}$/D',$who))return blocked(403);
            if($action==='history')return history($who,($in['progress']??null)===true,$view);
            if($action==='receipt'||$action==='cancel')return receipt($in,$who,$action==='cancel');
            if($action==='place'||$action==='placeWalletDemo')return place($in,$who);
            return blocked(400);
        }
    ]);
});
function moves($o){
    $delivery=$o->get_meta('_forus_connect_method')==='delivery';
    return ['received'=>['packing','cancelled'],'packing'=>[$delivery?'transit':'ready','cancelled'],
       'ready'=>['collected','cancelled'],'transit'=>['delivered']][$o->get_meta('_forus_connect_stage')]??[];
}
function can_update($o){
    return $o instanceof \WC_Order && enabled() && current_user_can('manage_woocommerce')
       && current_user_can('edit_shop_order',$o->get_id()) && $o->get_meta('_forus_connect_owner')
       && owned($o,$o->get_meta('_forus_connect_owner'));
}
add_action('woocommerce_admin_order_data_after_order_details',function($o){
    if(!can_update($o))return;
    $wallet=$o->get_meta('_forus_demo_wallet');
    if(in_array($wallet,DEMO_WALLETS,true))echo '<p class="form-field form-field-wide">Wallet preview · '.esc_html($wallet).' · Unpaid</p>';
    $campaign=$o->get_meta('_forus_connect_campaign');
    if($campaign)echo '<p class="form-field form-field-wide">Demo campaign link · '.esc_html($campaign).'</p>';
    echo '<p class="form-field form-field-wide"><strong>FORUS Connect · Unpaid demo</strong><br>'.
      esc_html(ucfirst($o->get_meta('_forus_connect_method')).' · '.(LABELS[$o->get_meta('_forus_connect_stage')]??'Review')).
      '<br>Use Order actions to simulate progress. Do not ship or collect payment.</p>';
});
add_filter('woocommerce_order_actions',function($actions,$o=null){
    if(!$o && isset($GLOBALS['theorder']))$o=$GLOBALS['theorder'];
    if(can_update($o))foreach(moves($o) as $next)$actions['forus_connect_'.$next]='Connect demo · '.LABELS[$next];
    return $actions;
},10,2);
foreach(LABELS as $state=>$label){
    add_action('woocommerce_order_action_forus_connect_'.$state,function($o)use($state,$label){
        if(!can_update($o))return;
        global $wpdb;
        $lock='fc_order_'.$o->get_id();
        if(1!==(int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)',$lock)))return;
        try{
            $fresh=wc_get_order($o->get_id());
            if(!can_update($fresh)||!in_array($state,moves($fresh),true))return;
            if(\WC_Data_Store::load('webhook')->search_webhooks(['status'=>'active']))return;
            $fresh->update_meta_data('_forus_connect_stage',$state);
            $fresh->update_meta_data('_forus_connect_changed',gmdate('c'));
            $fresh->save_meta_data();
            $fresh->add_order_note('Connect demo · '.$label.' · No payment or shipment.',0,true);
        }finally{$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
    });
}
