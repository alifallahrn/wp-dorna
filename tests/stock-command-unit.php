<?php
namespace WPDorna\Sync { class ProductWriter { const META_PRODUCT = '_dorna_product_id'; public $pending = array(); public function pending_invoice_product_ids(){return $this->pending;} } }
namespace {
define('DAY_IN_SECONDS',86400);
class WP_Error { public $code; public function __construct($code,$message){$this->code=$code;} }
class WC_Product { public $stock=8; public $manual='0'; public function get_meta($key,$single=true){return $key==='_dorna_product_id' ? 12 : $this->manual;} public function get_parent_id(){return 100;} public function update_meta_data($key,$value){$this->manual=$value;} public function set_manage_stock($value){} public function set_stock_quantity($value){$this->stock=$value;} public function save(){} }
function wc_get_product($id){return $id===101 ? $GLOBALS['target'] : false;}
require __DIR__ . '/../src/Publish/ProductPublisher.php';
$reflect=new \ReflectionClass(\WPDorna\Publish\ProductPublisher::class); $publisher=$reflect->newInstanceWithoutConstructor(); $field=$reflect->getProperty('writer'); $field->setAccessible(true); $writer=new \WPDorna\Sync\ProductWriter(); $field->setValue($publisher,$writer); $GLOBALS['target']=new WC_Product();
$input=array('woo_product_id'=>100,'woo_variation_id'=>101,'dorna_product_id'=>12,'mode'=>'manual','stock'=>5,'actual_stock'=>8);
$result=$publisher->stock($input); if ($result['stock']!==5 || $GLOBALS['target']->manual!=='1') throw new \RuntimeException('manual update failed');
$input['stock']=9; if (!($publisher->stock($input) instanceof WP_Error)) throw new \RuntimeException('excess accepted');
$input['stock']=6; $writer->pending=array(101=>true); if (!($publisher->stock($input) instanceof WP_Error) || $GLOBALS['target']->stock!==5) throw new \RuntimeException('pending order ignored');
$writer->pending=array(); $input['dorna_product_id']=13; if (!($publisher->stock($input) instanceof WP_Error)) throw new \RuntimeException('wrong product accepted');
echo "Stock command validation and pending-order tests passed\n";
}
