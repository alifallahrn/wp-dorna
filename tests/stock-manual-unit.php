<?php
namespace WPDorna\Support { class Money { public static function from_dorna($v, $c) { return $v; } } class Logger {} }
namespace {
define('DAY_IN_SECONDS', 86400);
class WC_Product {
 public $stock=5; public $meta='1';
 public function get_meta($k,$single=true){return $this->meta;}
 public function get_stock_quantity(){return $this->stock;}
 public function set_manage_stock($v){}
 public function set_stock_quantity($v){$this->stock=$v;}
 public function set_regular_price($v){} public function set_sale_price($v){} public function set_price($v){} public function set_date_on_sale_from($v){} public function set_date_on_sale_to($v){}
}
function wc_stock_amount($v){return (int)$v;}
require __DIR__ . '/../src/Sync/ProductWriter.php';
$writer=new \WPDorna\Sync\ProductWriter(new \WPDorna\Support\Logger());
$p=new WC_Product(); $writer->fill($p,['site_manual_stock'=>true,'site_actual_stock'=>10],'IRR'); if ($p->stock!==5) { throw new \RuntimeException('manual stock increased'); }
$writer->fill($p,['site_manual_stock'=>true,'site_actual_stock'=>3],'IRR',false); if ($p->stock!==3) { throw new \RuntimeException('manual stock was not capped'); }
$p->meta='0'; $writer->fill($p,['stock'=>8],'IRR'); if ($p->stock!==8) { throw new \RuntimeException('automatic sync or pending hold failed'); }
$writer->fill($p,['stock'=>5],'IRR',false); if ($p->stock!==8) { throw new \RuntimeException('automatic sync or pending hold failed'); }
echo "manual stock clamp and pending-order hold passed\n";
}
