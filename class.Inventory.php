<?php

//TODO: check in add_item for the barcode to be either an stock_id or a foreign_code
//	Add a check that the HOLDING TANK variable is set, and an error/redirect if not.
//	Add a report of items at the location.  Already have the code for finding the items... (see rep303)
//	Fix the bug where editing any but the last item nukes everything after the item being edited.
//	Add "clear cart" button for doing a few items at a time between submissions

require_once( 'class.generic_interface.php' ); 
define('ST_Inventory', 987 );
define('ST_INVENTORY', 98 );	//For REFERENCES

/** 
 *	This module is for doing a stock taking (aka inventory).
 *
 *	I use as much native FrontAccounting code as possible.
 *	
 *	You can do partial and full inventories.  When you do a count, any difference
 *	between your count and what FA thinks is on hand at that location is transfered
 *	(using FA transfer routines) to your HOLDING TANK (config variable)
 *
 *	You can also transfer ALL inventory in a location to either another location
 *	or to the Holding tank.  You would use this for when you set up a temporary
 *	location (shop at a trade fair) and then decommission the shop.  We do this
 *	for the summer where we travel to Highland Games, and at the end of the summer
 *	the inventory is transfered back to the other store locations.
 *	
 *
 *	Need a reminder to set that config item.
 */

//from inventory/transfers.php
$path_to_root = "../..";
include_once($path_to_root . "/includes/ui/items_cart.inc");
include_once($path_to_root . "/includes/session.inc");
include_once($path_to_root . "/includes/date_functions.inc");
include_once($path_to_root . "/includes/data_checks.inc");
include_once($path_to_root . "/inventory/includes/inventory_db.inc");

//From sales/Sales_inventory....
include_once($path_to_root . "/sales/includes/cart_class.inc");

include_once($path_to_root . "/includes/db/inventory_db.inc");

include_once($path_to_root . "/gl/includes/gl_db.inc");
include_once($path_to_root . "/includes/db/manufacturing_db.inc");


$path_to_root = "../..";
$page_security = 'SA_Inventory';
set_page_security( @$_SESSION['InventoryItems']->trans_type,
        array(  ST_Inventory=>'SA_Inventory',
                        ST_Inventory => 'SA_Inventory',
                        ST_CUSTDELIVERY => 'SA_Inventory',
                        ST_Inventory => 'SA_Inventory'),
        array(  'NewOrder' => 'SA_Inventory',
                        'ModifyOrderNumber' => 'SA_Inventory',
                        'AddedID' => 'SA_Inventory',
                        'UpdatedID' => 'SA_Inventory',
                        'NewQuotation' => 'SA_Inventory',
                        'ModifyQuotationNumber' => 'SA_Inventory',
                        'NewQuoteToSalesOrder' => 'SA_Inventory',
                        'AddedQU' => 'SA_Inventory',
                        'UpdatedQU' => 'SA_Inventory',
                        'NewDelivery' => 'SA_Inventory',
                        'AddedDN' => 'SA_Inventory',
                        'NewInvoice' => 'SA_Inventory',
                        'AddedDI' => 'SA_Inventory'
                        )
);




/**************************************************************
 *
 *	This module allows an employee to do a partial stock taking
 *
 **************************************************************/

/*************************************************************************//**
 *
 *	Class Inventory is the routines for doing a stock taking.
 *
 *	Class Inventory is the routines for doing a stock taking.
 *	It also allows you to do inventory transfers of ALL inventory
 *	without having to count those items at both locations.  
 *	ASSUMPTION is that you will do an appropriate inventory count later.
 *
 * ***************************************************************************/
class Inventory extends generic_interface
{
	//var $ ;
	var $mailto;		//!< mailto address for emailing reports.  Not implemented currently 
	var $email_subject;	//!< email subject line.  Not currently implemented.
	var $email_body;
	var $csv_filename;
	var $pretty_filename;
	var $location;		//Inventory location
	var $holdtank;		//!< Location that acts as holding tank for corrections.  Config Value
	var $to_location;	//!< Used for the xfer_all functions
	var $from_location;	//!< Used for the xfer_all functions
	var $url;
	//var $javascript; 	//in generic_interface 	//in generic_interface
	var $trans_type;
	var $trans_no;
	var $barcode;
	var $locationPrefix;
	var $locationPrefix2;
	var $line_items;	//Set as [$count][...].  	//quantity = amount being transferred (diff).  
								//counted is how many we counted.  
								//qoh is how many the system thinks we have at this location
								//stock_id is the stock_id in stock_master
	var $reference;		//set in create_cart
	var $Comments;
	var $document_date;
	var $ex_rate;
	var $deliver_to;
	var $delivery_address;
	//var $cart_id;
	//var $cart;	//includes/ui/items_cart.inc
	var $copyfromcount;
	var $copytocount;
	var $title;
	var $path_to_root;
	var $update_quantity;
	var $add_quantity;
	var $item_text;
	var $stock_id;
	var $change_line_number;
	var $table_interface;
	/********************************************************************************//**
	 *
	 * Constructor
	 *
	 * The params for this constructor are not needed for this particular function;
	 * They are needed for compatibility to generic_interface which this class extends
	 * so that we don't break the parent constructor.
	 *
	 * Generic_interface gives us the routines that allow us to set actions and 
	 * the forms/routines that we are supposed to then call without having to 
	 * write a bunch of if/then/else statements.  (see $this->tabs).  It also
	 * gives us the generic CONFIG VARIABLES (see $this->config_values) which
	 * are then presented on the configuration tab, and stored in the modules prefs table.
	 *
	 * *********************************************************************************/
	function __construct( $host, $user, $pass, $database, $pref_tablename )
	{
		parent::__construct( $host, $user, $pass, $database, $pref_tablename );
		global $path_to_root;
		$this->path_to_root = $path_to_root;
		$this->copyfromcount = 0;
		$this->copytocount = 0;
		
		$this->config_values[] = array( 'pref_name' => 'holdtank', 'label' => 'Inventory HOLDING tank Code.' );
		
		//The forms/actions for this module
		//Hidden tabs are just action handlers, without accompying GUI elements.
		//$this->tabs[] = array( 'title' => '', 'action' => '', 'form' => '', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Configuration', 'action' => 'config', 'form' => 'config_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Init Tables', 'action' => 'init_tables_form', 'form' => 'init_tables_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Init Tables Completed', 'action' => 'init_tables_completed_form', 'form' => 'init_tables_completed_form', 'hidden' => TRUE );
		
		$this->tabs[] = array( 'title' => 'Install Module', 'action' => 'install', 'form' => 'install', 'hidden' => TRUE );
		$this->tabs[] = array( 'title' => 'Config Updated', 'action' => 'update', 'form' => 'updateprefs', 'hidden' => TRUE );
		$this->tabs[] = array( 'title' => 'Inventory Scan', 'action' => 'scan_form', 'form' => 'scan_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Inventory Count', 'action' => 'Inventory_form', 'form' => 'Inventory_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Inventory Over and Under', 'action' => 'call_overunder', 'form' => 'overunder_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Inventory Over and Under', 'action' => 'overunder', 'form' => 'overunder_form', 'hidden' => TRUE );
		$this->tabs[] = array( 'title' => 'Process Transfer', 'action' => 'process', 'form' => 'process_form', 'hidden' => TRUE );

		$this->tabs[] = array( 'title' => 'Transfer ALL inventory between locations', 'action' => 'xfer_all_to_location_form', 'form' => 'xfer_all_to_location_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Transfer step 2 ALL inventory between locations', 'action' => 'xfer_all_to_location', 'form' => 'xfer_all_to_location', 'hidden' => TRUE );
		$this->tabs[] = array( 'title' => 'Transfer ALL inventory to HOLDING', 'action' => 'xfer_all_to_holding_form', 'form' => 'xfer_all_to_holding_form', 'hidden' => FALSE );
		$this->tabs[] = array( 'title' => 'Transfered ALL inventory to HOLDING', 'action' => 'xfer_all_to_holding', 'form' => 'xfer_all_to_holding', 'hidden' => TRUE );


		$this->javascript = get_js_open_window(900, 500);
		$this->javascript .= get_js_date_picker();

		//Using 998 and 999 to be the starting numbers for barcodes indicating location
		$this->set_var( 'locationPrefix', "999" );
		$this->set_var( 'locationPrefix2', "998" );
		$this->item_text = null;
		require_once( '../ksf_modules_common/class.table_interface.php' );
		$this->table_interface = new table_interface();

		$this->trans_type = ST_LOCTRANSFER;
		/* in handlePost
		if( isset( $_POST['location'] ) )
		{
			$this->setLocation( $_POST['location'] );
		}
		 */
		if( isset( $_GET['location'] ) )
		{
			$this->setLocation( $_GET['location'] );
		}
	 	//$this->trans_type = ST_Inventory;
		global $Refs;
	        //$this->reference = $Refs->get_next($this->trans_type);
	        $this->reference = rand();
		$this->create_cart();
		$this->handlePOST();
	}
        function install()
        {
                $this->create_prefs_tablename();
                $this->loadprefs();
                $this->updateprefs();
                if( isset( $this->redirect_to ) )
                {
                        header("location: " . $this->redirect_to );
		}
		
        }
	function handlePOST()
	{
		//display_notification( __method__ . ":" . __LINE__ . " handlePost" );
		global $Ajax;
		if (isset($_POST['AddItem']))
		        $this->handle_new_item();
		if (isset($_POST['document_date']))
			$this->document_date = $_POST['document_date'];
		if (isset($_POST['location']))
		{
			$this->location = $_POST['location'];
		}
		if (isset($_POST['from_location']))
		{
			$this->from_location = $_POST['from_location'];
		}
		if (isset($_POST['to_location']))
		{
			$this->to_location = $_POST['to_location'];
		}
		else
		{
			$this->to_location = $this->holdtank;
		}
		if (isset($_POST['UpdateItem']))
		{
		        $this->handle_update_item();
			$this->copy_to_session();
		}
		$id = find_submit('Delete');
		if ($id!=-1)
		{
		        $this->handle_delete_item($id);
			$this->copy_to_session();
		}
	$Ajax->activate('items_table');
	return;
	}
	function write()
	{
	}
	function process_inventory()
	{
/*
 *	Don't do anything until modded
 */
	return;
	}
	function submenu_choices()
	{
		if (isset($_GET['AddedID'])) {
		        $inventory_no = $_GET['AddedID'];
		        display_notification_centered(sprintf( _("Order # %d has been entered."),$inventory_no));
		
		        submenu_view(_("&View This Order"), ST_Inventory, $inventory_no);
		
		        submenu_print(_("&Print This Order"), ST_Inventory, $inventory_no, 'prtopt');
		        submenu_print(_("&Email This Order"), ST_Inventory, $inventory_no, null, 1);
		        set_focus('prtopt');
		
		        submenu_option(_("Make &Delivery Against This Order"),
		                "/sales/customer_delivery.php?OrderNumber=$inventory_no");
		
		        submenu_option(_("Work &Order Entry"),  "/manufacturing/work_inventory_entry.php?");
		
		        submenu_option(_("Enter a &New Order"), "/sales/sales_inventory_entry.php?NewOrder=0");
		
		        display_footer_exit();
		} elseif (isset($_GET['UpdatedID'])) {
		        $inventory_no = $_GET['UpdatedID'];
		
		        display_notification_centered(sprintf( _("Order # %d has been updated."),$inventory_no));
		
		        submenu_view(_("&View This Order"), ST_Inventory, $inventory_no);
		
		        submenu_print(_("&Print This Order"), ST_Inventory, $inventory_no, 'prtopt');
		        submenu_print(_("&Email This Order"), ST_Inventory, $inventory_no, null, 1);
		        set_focus('prtopt');
		
		        submenu_option(_("Confirm Order Quantities and Make &Delivery"),
		                "/sales/customer_delivery.php?OrderNumber=$inventory_no");
		
		        submenu_option(_("Select A Different &Order"),
		                "/sales/inquiry/sales_inventorys_view.php?OutstandingOnly=1");
		
		        display_footer_exit();
		
		} 
		else
		{
		}
	}
	/********************************************************************************************************//**
	 *
	 *	copy_from_session
	 *	Copies out of $_SESSION into a CART structure the line items
	 *	including stock_id, qoh, quantity, etc.
	 *	Also includes from_location and to_location
	 *
	 *	@param NONE
	 *	@return NONE
	 *
	 * **********************************************************************************************************/
	function copy_from_session()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$this->copytocount++;
		//display_notification( "copyto count: " . $this->copytocount++ );

		//Copy from SESSION to cart

		$json = $_SESSION['InventoryItems'];
		//display_notification( __LINE__ . " Copy_from_session InventoryItems: " . $json );
		//unset( $_SESSION['InventoryItems'] );
		$data = json_decode( $json, true );
		//if( is_array( $data ) )
		//{
			foreach( $data as $line )
			{
				//For a stock taking, can't count what isn't there BUT we can set 0 (used during transfers)
				//Also no point having something without the stock_id
				if( $line['counted'] >= 0 AND isset( $line['stock_id'] ) )
				{
					$this->barcode = $line['stock_id'];	//so find_cart_item can find it...
					$lineno = $this->find_cart_item();
					if( $lineno >= 0 )
					{
						//consolidate all of the same line items onto 1
						$count = $lineno;
						$this->line_items[$count]['counted'] += $line['counted'];
						$this->line_items[$count]['qoh'] += $line['qoh'];
						$this->line_items[$count]['quantity'] += $line['quantity'];
				//		$this->line_items[$count]['item_description'] = $line['item_description'];
					}
					else
					{
						//Item not yet in the cart.
						$count = count($this->line_items);
						//display_notification( $line['stock_id'] );
						//display_notification( $line['counted'] );
						$this->line_items[$count]['stock_id'] = $line['stock_id'];
						$this->line_items[$count]['counted'] = $line['counted'];
						if( isset( $line['qoh'] ) )
							$this->line_items[$count]['qoh'] = $line['qoh'];
						if( isset( $line['quantity'] ) )
							$this->line_items[$count]['quantity'] = $line['quantity'];
						if( isset( $line['item_description'] ) )
							$this->line_items[$count]['item_description'] = $line['item_description'];
						else
							$this->line_items[$count]['item_description'] = "";
					}
				}
			}
		//}
		if( isset( $_SESSION['reference'] ) )
		{
	        	$this->reference = $_SESSION['reference'];
		}
		if( isset( $_SESSION['Comments'] ) )
		{
	        	$this->Comments =  $_SESSION['Comments'];
		}
		if( isset( $_SESSION['document_date'] ) )
		{
	        	$this->document_date = $_SESSION['document_date'];
		}
		if( isset( $_SESSION['location'] ) )
		{
	        	$this->location = $_SESSION['location'];
		}
		if( isset( $_SESSION['from_location'] ) )
		{
	        	$this->from_location = $_SESSION['from_location'];
		}
		if( isset( $_SESSION['to_location'] ) )
		{
	        	$this->to_location = $_SESSION['to_location'];
		}
	}
	function copy_to_session()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$this->copyfromcount++;
		//display_notification( "copyfrom count: " . $this->copyfromcount++ );

		//Copy from cart to SESSION
		$count = 0;
		$l2 = array();
		foreach( $this->line_items as $line_item )
		{
			//can't have less than 0 of something
			if( $line_item['counted'] >= 0 )
			{
				//no point having a count on a NULL stock_id
				if( isset( $line_item['stock_id'] ) )
				{
					$l2[$count]['stock_id'] = $line_item['stock_id'];
					$l2[$count]['counted'] = $line_item['counted'];
					if( isset( $line_item['qoh'] ) )
						$l2[$count]['qoh'] = $line_item['qoh'];
					if( isset( $line_item['quantity'] ) )
						$l2[$count]['quantity'] = $line_item['quantity'];
					if( isset( $line_item['item_description'] ) )
						$l2[$count]['item_description'] = utf8_encode( $line_item['item_description'] );
					$count++;
					//display_notification( "Copy2 count2: " . $count );
				}
			}
		}
		        
		$json = json_encode( $l2 );
		//unset( $_SESSION['InventoryItems'] );
		$_SESSION['InventoryItems'] = $json;
		//display_notification( __LINE__ . " Copy_to_session JSON: " . $json );

	        $_SESSION['reference'] = $this->reference;
	        $_SESSION['Comments'] = $this->Comments;
	
	        $_SESSION['document_date'] = $this->document_date;
	        $_SESSION['location'] = $this->location;
	        $_SESSION['to_location'] = $this->to_location;
	        $_SESSION['from_location'] = $this->from_location;
		//display_notification( "Copy TO session location: " . $this->location );
	        //$_SESSION['cart_id'] = $this->cart_id;
	}

	function line_start_focus() 
	{
	  global        $Ajax;
	
	  $Ajax->activate('items_table');
	  set_focus('_stock_id_edit');
	}

	/*@bool@*/ 
	function can_process() 
	{
	
	        global $Refs, $SysPrefs;
		$input_error = 0;
	
	       	if (!$Refs->is_valid($this->reference) )
	        {
	                display_error(_("You must enter a reference."));
			$this->reference = rand();
			return $this->can_process();
	                //set_focus('ref');
	                //$input_error = 1;
	        }
	        elseif (!is_new_reference($this->reference, ST_LOCTRANSFER))
	        {
	                //display_error(_("The entered reference is already in use.  Trying another"));
			$this->reference = rand();
			return $this->can_process();
	                //set_focus('ref');
	                $input_error = 1;
	        }
	        elseif (!is_date($this->document_date))
	        {
	                display_error(_("The entered transfer date is invalid."));
	                set_focus('AdjDate');
	                $input_error = 1;
	        }
	        elseif (!is_date_in_fiscalyear($this->document_date))
	        {
	                display_error(_("The entered date is not in fiscal year."));
	                set_focus('AdjDate');
	                $input_error = 1;
	        }
	        elseif ($this->holdtank == $this->from_location)
	        {
	                display_error(_("The locations to transfer from must not be the holding tank."));
	                set_focus('FromStockLocation');
	                $input_error = 1;
	        }
	        elseif ($this->from_location == $this->to_location)
	        {
	                display_error(_("The locations to transfer from and to must be different."));
	                set_focus('FromStockLocation');
	                $input_error = 1;
	        }
	        if ($input_error == 1)
			return FALSE;
		else
			return TRUE;
	}

	function handle_update_item()
	{
	
	        if( $_POST['UpdateItem'] != '' ) 
		{
/*
			foreach( $_POST as $key=>$val )
				//echo "UpdateItem POST values " . $key . "::" . $val . "<br />";
				 display_notification( __LINE__ . " UpdateItem POST values " . $key . "::" . $val  );
*/
			$this->line_items[$_POST['LineNo']]['counted'] = $_POST['counted'];
			display_notification( __LINE__ . ' updated counted for ' . $this->line_items[$_POST['LineNo']]['stock_id'] . ' to ' . $this->line_items[$_POST['LineNo']]['counted'] );
	        }
		//$this->copy_to_session();
	        $this->page_modified();
	  	$this->line_start_focus();
	}
	function handle_delete_item($line_no)
	{
	    	//$this->cart->remove_from_cart($line_no);
		//$lineno = $this->find_cart_item();
		display_notification( __LINE__ . ' handle_delete removing ' . $line_no . " item " . $this->line_items[$line_no]['stock_id'] );
		$this->line_items[$line_no]['stock_id'] = null;
		$this->line_items[$line_no]['counted'] = null;
		//$this->line_items[$line_no] = null;
		$this->copy_to_session();
	        $this->page_modified();
	  	$this->line_start_focus();
	}
	function isStockid( $stock_id )
	{
		//echo __LINE__ . " DEBUG: isStockid<br />";
		include_once( $this->path_to_root . "/includes/db/inventory_db.inc" );
		return is_inventory_item( $stock_id );
	}
	/*@array@*/ function isItemCode( $item_code )
	{
		//echo __LINE__ . " DEBUG: isItemCode<br />";
	//Is the code in the Item_code table AND is NOT the native master code
        	$sql = "SELECT stock_id FROM "
        	        //. $this->tb_pref ."item_codes "
        	        . TB_PREF ."item_codes "
        	        . " WHERE item_code=".db_escape($item_code)."
        	                AND stock_id!=".db_escape($item_code);
        	$res = db_query($sql, "where used query failed");
		$fet = db_fetch_assoc( $res );
		if( count( $fet ) > 0  )
		{
			echo __FILE__ . ":" . __LINE__ . " DEBUG: isItemCode count > 0<br />";
		//should we set the data into a set of variables?
			return TRUE;
		}
		return FALSE;
	}
	function get_item_description()
	{
		//Using stock_id get the description

 		$item_row = get_item($this->stock_id);	//includes/db/inventory_db.inc
		$ret = "Item not found in stock_master";

                if ($item_row == null)
		{
                        display_error("invalid item : $stock_id", "");
		}
		if( strlen($item_row["description"]) > 1)
			$ret = $item_row["description"];

		return $ret;
	}
	function add_item()
	{
		$line = $this->find_cart_item();
		if( $line >= 0 )
		{
			$this->line_items[$line]['counted'] = $this->line_items[$line]['counted'] + $this->add_quantity;
		}
		else
		{
			$newcount = count($this->line_items);

			//NEED to check foreign_codes to see if it is the item, or a SKU?
			if( $this->isStockid( $this->barcode ) )
			{
				//USE as is
				$this->stock_id = $this->barcode;
			}
			else
			{
				$ItemCodeArr = $this->isItemCode( $this->barcode );
				if( $ItemCodeArr != FALSE )
				{
					//convert to master sku (stock_id)
					$this->stock_id = $ItemCodeArr['stock_id'];
					//$this->stock_id = $VAR->stock_id;
				}
				else
				{
					//we don't have the item YET.
					$this->stock_id = $this->barcode;
				}
			}
				//$this->stock_id = $this->barcode;
			//display_notification( __LINE__ . ' post stock_master check ' . $this->stock_id );
			$this->line_items[$newcount]['stock_id'] = $this->stock_id;
			$this->line_items[$newcount]['counted'] = $this->add_quantity;
			if( isset( $this->item_text ) )
				$this->line_items[$newcount]['item_description'] = $this->item_text;
			else
				$this->line_items[$newcount]['item_description'] = $this->get_item_description();
			//display_notification( __LINE__ . ' text ' . $this->line_items[$newcount]['item_description'] );
			//$this->copy_to_session();
		}
		$this->copy_to_session();
	        //$this->page_modified();
		global $Ajax;
		$Ajax->activate('items_table');
	}
	function find_cart_item()
	{
		//echo __LINE__ . " DEBUG: find_cart_item: Barcode " . $this->barcode . "<br />";
		$count = 0;
		$itemcount = count( $this->line_items );
		//echo __LINE__ . " DEBUG: find_cart_item: itemcount in cart: " . $itemcount . "<br />";
		//display_notification( "511: " . var_dump( $_POST ) );
		for( $count; $count < $itemcount; $count++ )
		{
			if( isset( $_POST['stock_id'] ) )
			{
				if( $this->line_items[$count]['stock_id'] == $_POST['stock_id'] )
				{
					return $count;
				}
			}
			else
			if( isset( $this->barcode ) )
			{
				if( $this->line_items[$count]['stock_id'] == $this->barcode )
				{
					return $count;
				}
			}
			//display_notification( __LINE__ . " count: " . $count . "::stock_id: " . $this->line_items[$count]['stock_id'] . "::barcode: " . $this->barcode . ":<br />" );
			//echo __LINE__ .  " DEBUG: count: " . $count . "::stock_id: " . $this->line_items[$count]['stock_id'] . "::barcode: " . $this->barcode . ":<br />";
		}
		return -1;
	}
	function handle_new_item()
	{
		//Need to add item onto the cart
	
		$this->barcode = get_post('stock_id');
		//$this->item_text = get_post('_stock_id_text');
		$this->add_quantity = get_post('counted');
		$this->add_item();
	        unset($_POST['_stock_id_edit'], $_POST['stock_id']);
	        $this->page_modified();
	        $this->line_start_focus();
	}
	function create_cart()
	{
		//Check to see if we have a cart in progress
		if( !isset( $_SESSION['InventoryItems'] ) )
		{
			$this->tran_date = new_doc_date();
			$this->copy_to_session();
		}
		else
		{
	        	$this->copy_from_session();	//Copy line items into cart from SESSION
		}
	}

	/*@bool@*/ 
	function hasBarcode()
	{
		return FALSE;
	}
	function display_inventory_header( $hidden_action = "")
	{

        	start_outer_table(TABLESTYLE, "width=70%");
        	table_section(1);
		//label, name, selected, showAll, submit_on_change
        	locations_list_cells(_("Inventory Location:"), 'from_location', $this->from_location, FALSE, FALSE);	//includes/ui/ui_lists.inc
        	table_section(2, "33%");
		//$label, $name, $title=null, $check=null, $inc_days=0, $inc_months=0, $inc_years=0, $params=null, $submit_on_change=false)
    		date_row(_("Date:"), 'document_date', $this->document_date, true, 0, 0, 0, null, TRUE);
        	table_section(3, "33%");
 		//ref_row(_("Reference:"), 'ref', '', $Refs->get_next(ST_INVENTORY));

	//	count_types_list_row();...partial or FULL
    	//	movement_types_list_row(_("Transfer Type:"), 'type', null);
		hidden( 'action', $hidden_action );
        	end_outer_table(1); // outer table
	}
	function upc_table()
	{
                start_table();
                table_section_title(_("Scan Barcode"));
                label_row("&nbsp;", NULL);
               	label_row(_("Please scan the product's barcode"), NULL);
		text_row( "UPC", "UPC", "UPC", 20, 40);
		hidden( 'action', 'scan_form' );
		submit_center( "scan_form", "Submit UPC" );
		//submit_center( "SubmitUPC", "Submit UPC" );
	               //button_cell('Submit', _("Submit"), _('Submit'), ICON_UPDATE);
		       //var_dump( $_SESSION );
                table_section(1);
		end_table();
	}
	function scan_form()
	{
        	global $Refs;
		$this->title = "Inventory Scan Form";

		//This will display the form on which the inventory is scanned.
		//This will only insert a count of the product, for the location

		        //UPC is set.  Can be one of:
		        //      1 - loc set and a new location code.  Don't care about the media code.
		        //      2 - loc set and a media code.  Can update the database and clear media.
		        //      3 - loc not set and a loc code.  Step 1
		        //      4 - loc not set and a media code.  Still need a location.
		        //      5 - loc set, media set, new media scanned but previous not cleared for some reason

		//$this->copy_from_session();
                start_form();
		if( isset(  $_POST['AddedID'] ) )
		{
			echo "View transfer <href=" . $this->path_to_root . "/inventory/view/view_transfer.php?trans_no=" . $_POST['AddedID'] . ">" . $_POST['AddedID'] . "</a><br />"; 
		}
		$this->display_inventory_header( "scan_form" );
		echo "<br /><h2>NOTE</h2><br />The scanned barcode/upc/stock_id must match casewise what is in the inventory.  If there is different character cases<br />";
		echo "the program will find the QOH but will not add together the various products that are really the same.<br />";
                start_table();


	 	if (!isset($_POST['UPC']))
	 	{
		        //echo "UPC Not set<br />"; //First time to tab...
			//hidden("location");
		        if( $this->hasBarcode() )
		        {
		                //clear the barcode
		                $this->set_var( "barcode", "" );
		        }
			$this->upc_table();
	 	}
		else
		{
			//UPC set so we need to do something with it.
		        $this->set_var( "barcode", $_POST['UPC'] );
		        $this->set_var( "add_quantity", 1 );
	
			$this->add_item();
			$this->upc_table();
		        echo "DEBUG: Barcode is " . $_POST['UPC'] . "<br />";
			if( $this->hasBarcode() )
		        {
		                //Is not a location code so is a UPC/EAN barcode
		                //need to replace the current this-barcode
		                //Case 5 variation
		                if( $this->isSameBarcode( $_POST['UPC'] ) )
		                {
		                        //Why did we rescan this code?
		                        echo "We just scanned this code.  Did you intend to do this?";
		                }
		                else
		                {
		                        //case 2 partial
		                        //case 4 partial
		                        //case 5 partial
		                        $this->set_var( "barcode", $_POST['UPC'] );
		                        echo "DEBUG: Setting Barcode 1 <br />";
		                }
		        }
		        else
		        {
		                //In this case we have a UPC/EAN for the first time.
		                //Set the this-barcode
		                //case 2 partial
		                //case 4 partial
		                //case 5 partial
		                $this->set_var( "barcode",  $_POST['UPC'] );
		                echo "DEBUG: Setting Barcode 2<br />";
		        }
		}
                end_table();
                end_form();
	}
/*
	function email()
	{
		$go = 0;
		//Requires mailto (address), subject, and body to be set.
                if( !isset( $this->mailto ) )
                {
			display_notification("Destination EMAIL address not set!");
			$go--;
		}
                if( !isset( $this->email_subject ) )
                {
			display_notification("EMAIL subject not set!");
			$go--;
		}
                if( !isset( $this->email_body ) )
                {
			display_notification("EMAIL body not set!");
			$go--;
		}
		if( $go < 0 )
		{
			return FALSE;
		}
                        $headers = 'From: sales@fraserhighlandshoppe.ca' . "\r\n" .
                            'Reply-To: sales@fraserhighlandshoppe.ca' . "\r\n";

                        return mail($this->mailto, $this->email_subject, $this->email_body, $headers);
	}
*/
	function get_item_qoh_location( $stock_id )
	{
                // collect quantities by stock_id
		return get_qoh_on_date($stock_id, $this->from_location, $this->document_date);	//includes/db/inventory_db.inc
	}
	function get_items_qoh_location()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		//Run through the entire list getting the QOH for each
                foreach ($this->line_items as $line_no => $line_item)
                {
			$this->line_items[$line_no]['qoh'] = $this->get_item_qoh_location($this->line_items[$line_no]['stock_id']);
                }
	}
	function call_table( $action, $msg )
	{
		//display_notification( __method__ . ":" . __LINE__  );
                start_form(true);
                 start_table(TABLESTYLE2, "width=40%");
                 table_section_title( $msg );
                 hidden('action', $action );
                 end_table(1);
                 submit_center( $action, $msg );
                 end_form();
	}

	/*****************************************************************************************************************
	 *
	 * 	function xfer_all_to_location
	 *
	 * 	This function will transfer all inventory from a given location
	 * 	into another.  You would use this if you have a temporary
	 * 	inventory location (i.e. trade show/farmers market) where you bring
	 * 	inventory from multiple locations into 1 so you sell out of one place
	 * 	at that show/market rather than having to hunt for the inventory and 
	 * 	worse having one order from multiple locations.
	 *
	 *
	 *
	 *****************************************************************************************************************/
	function xfer_all_to_location()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		//We are given the from, to and date
		$this->to_location = $_POST['to_location'];
		$this->xfer_all_settings( "xfer" );
		$this->xferall_form();	
	}
	function xfer_all_to_holding()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$this->to_location = $this->holdtank;
		$this->xfer_all_settings( "zero" );
		$this->overunder_form();
	}
	function xfer_all_settings( $action )
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$this->document_date = $_POST['document_date'];
		$this->from_location = $_POST['from_location'];
		display_notification( __method__ . ":" . __LINE__ . " From " . $this->from_location . " to " . $this->to_location );
		$this->add_all_list( $action );
		//display_notification( __method__ . ":" . __LINE__ . " Copy cart to Session" );
		$this->copy_to_session();
	}
	//Find the list of items in inventory in the FROM location, and add to transfer list
	function add_all_list( $action = "zero" )
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$sql = "SELECT ".TB_PREF."stock_master.category_id,
				".TB_PREF."stock_category.description AS cat_description,
				".TB_PREF."stock_master.stock_id,
				".TB_PREF."stock_master.units,
				".TB_PREF."stock_master.description, ".TB_PREF."stock_master.inactive,
				IF(".TB_PREF."stock_moves.stock_id IS NULL, '', ".TB_PREF."stock_moves.loc_code) AS loc_code,
				SUM(IF(".TB_PREF."stock_moves.stock_id IS NULL,0,".TB_PREF."stock_moves.qty)) AS QtyOnHand
			FROM (".TB_PREF."stock_master,
				".TB_PREF."stock_category)
			LEFT JOIN ".TB_PREF."stock_moves ON
				(".TB_PREF."stock_master.stock_id=".TB_PREF."stock_moves.stock_id)
			WHERE ".TB_PREF."stock_master.category_id=".TB_PREF."stock_category.category_id
				AND (".TB_PREF."stock_master.mb_flag='B' OR ".TB_PREF."stock_master.mb_flag='M')
				AND IF(".TB_PREF."stock_moves.stock_id IS NULL, '1=1',".TB_PREF."stock_moves.loc_code = ".db_escape($this->from_location).")
			GROUP BY ".TB_PREF."stock_master.category_id,
				".TB_PREF."stock_category.description,
				".TB_PREF."stock_master.stock_id,
				".TB_PREF."stock_master.description
			ORDER BY ".TB_PREF."stock_master.category_id,
				".TB_PREF."stock_master.stock_id";
	
	    	$res = db_query($sql,"No transactions were returned");
		while ($trans=db_fetch($res))
		{
			//No need to add items that have 0 items already
			if( 0 != $trans['QtyOnHand'] )
			{
				$this->set_var( "barcode", $trans['stock_id'] );
				if( "zero" == $action )
					$this->set_var( "add_quantity", 0 );
				else
				if( "xfer" == $action )
					$this->set_var( "add_quantity", $trans['QtyOnHand'] );
				$this->add_item();
			}
		}
		if( !isset( $this->line_items ) )
			$this->line_items = array();

	}
	/****************************************************************//**
	 *
	 *	xfer_all_to_holding_form displays a button to initiate the transfer
	 *
	 *	This function displays the form with a button to initiate a transfer
	 *	of ALL inventory at a location to the HOLDING tank.  It zero's the
	 *	inventory count for any items that have more than 0 items showing
	 *	as on hand.
	 *
	 * *******************************************************************/
	function xfer_all_to_holding_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		//Used when we stand down a location like Highland Games
		start_form();
        	start_outer_table(TABLESTYLE, "width=70%");
		table_section(1);
		//			$label, $name, $selected_id=null, $all_option=false, $submit_on_change=false
        	locations_list_cells(_("Transfer ALL Inventory FROM Location:"), 'from_location', $this->from_location, FALSE, FALSE);	//includes/ui/ui_lists.inc
        	table_section(2, "33%");
		//          $label, $name, $title=null, $check=null, $inc_days=0, $inc_months=0, $inc_years=0, $params=null, $submit_on_change=false)
    		date_row(_("Date:"), 'document_date', $this->document_date, true, 0, 0, 0, null, FALSE);
        	table_section(3, "33%");
		end_outer_table();
		$this->call_table( 'xfer_all_to_holding', "Transfer ALL inventory" );
		end_form();

	}
	/****************************************************************//**
	 *
	 *	xfer_all_to_location_form displays a button to initiate the transfer
	 *
	 *	This function displays the form with a button to initiate a transfer
	 *	of ALL inventory from one location to another.  It zero's the
	 *	inventory count for any items that have more than 0 items showing
	 *	as on hand at the FROM location and using FA routines transfers
	 *	that count to the TO location.
	 *
	 * *******************************************************************/
	function xfer_all_to_location_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		start_form();
        	start_outer_table(TABLESTYLE, "width=70%");
		table_section(1);
        	locations_list_cells(_("Inventory FROM Location:"), 'from_location', $this->from_location, FALSE, FALSE);	//includes/ui/ui_lists.inc
		locations_list_cells(_("Inventory TO Location:"), 'to_location', $this->to_location, FALSE, FALSE);	//includes/ui/ui_lists.inc
        	table_section(2, "33%");
    		date_row(_("Date:"), 'document_date', $this->document_date, true, 0, 0, 0, null, FALSE);
        	table_section(3, "33%");
		end_outer_table();
		$this->call_table( 'xfer_all_to_location', "Transfer ALL inventory" );
		end_form();
	}
	 
	function xferall_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		//In this form we will display the list of items the system thinks is on hand

		$this->title = "Transfer ALL Inventory from one location to another";
  		$_SESSION['page_title'] = _($help_context = $this->title);
		$this->page_title = $_SESSION['page_title'];

			$this->get_items_qoh_location();
			$this->copy_to_session();
	                start_form();
			$this->display_inventory_header( "xferall_form" );
			$doEdit = FALSE;
			$showStock = FALSE;
			
			$this->display_adjustment_items(_("Items for Transfer"), $doEdit, $showStock, "xfer");
			$this->copy_to_session();
			hidden( 'AdjDate', $this->document_date );
			hidden( 'from_location', $this->from_location );
			hidden( 'to_location', $this->to_location );
			hidden( 'ref', $this->reference );
			hidden( 'action', 'process' );
			submit_center('process', _("Transfer Inventory from " . $this->from_location . " to " . $this->to_location) );
			end_form();
	}
	function overunder_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		//In this form we will display the list of items we've taken in inventory and show
		//how many are in stock for the location selected.

		$this->title = "Inventory Over and Under";
  		$_SESSION['page_title'] = _($help_context = $this->title);
		$this->page_title = $_SESSION['page_title'];
		if( count( $this->line_items ) > 0 )
		{
			$this->get_items_qoh_location();
			$this->copy_to_session();
	                start_form();
			$this->display_inventory_header( "overunder_form" );
			$doEdit = FALSE;
			$showStock = TRUE;
			
			$this->display_adjustment_items(_("Items for Transfer"), $doEdit, $showStock, "inventory");
			$this->copy_to_session();
			hidden( 'AdjDate', $this->document_date );
			hidden( 'from_location', $this->from_location );
			hidden( 'to_location', $this->holdtank );
			hidden( 'ref', $this->reference );
			hidden( 'action', 'process' );
			submit_center('process', _("Transfer Difference to Holding") );
			end_form();
		}
	}
	function Inventory_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
  //      	global $Refs;
		$this->title = "Inventory Stock Taking";
		$_SESSION['page_title'] = _($help_context = $this->title);
		$this->to_location = $this->holdtank;

                start_form();
		display_notification( "There is a BUG with doing an update. Items after the updated item gets dropped. If it is the last item in the list, go for it." );
		if( isset(  $_POST['AddedID'] ) )
		{
			echo "View transfer <href=" . $this->path_to_root . "/inventory/view/view_transfer.php?trans_no=" . $_POST['AddedID'] . ">" . $_POST['AddedID'] . "</a><br />"; 
		}
		$this->display_inventory_header( "Inventory_form" );
		$this->display_adjustment_items(_("Items for adjustment"), TRUE, FALSE, "inventory");
		$this->adjustment_options_controls();
		end_form();
	
                start_form();
	    	div_start('items_table_buttons');
		hidden( 'action', 'call_overunder' );
		submit_center('overunder', _("Show Over and Under Stock Count ") );
		div_end();
		end_form();
	
	}
	/*Not currently called?*/
	function config_form()
	{
                start_form(true);
		if( isset(  $_POST['AddedID'] ) )
		{
			echo "View transfer <href=" . $this->path_to_root . "/inventory/view/view_transfer.php?trans_no=" . $_POST['AddedID'] . ">" . $_POST['AddedID'] . "</a><br />"; 
		}
                start_table(TABLESTYLE2, "width=40%");
                $th = array("Config Variable", "Value");
                table_header($th);
                $k = 0;
                alt_table_row_color($k);
                        /* To show a labeled cell...*/
                        //label_cell("Table Status");
                        //if ($this->found) $table_st = "Found";
                        //else $table_st = "<font color=red>Not Found</font>";
                        //label_cell($table_st);
                        //end_row();
		//This currently only puts text boxes on the config screen!
                foreach( $this->config_values as $row )
                {
                                text_row($row['label'], $row['pref_name'], $this->$row['pref_name'], 20, 40);
                }
                end_table(1);
                if (!$this->found) {
                    hidden('action', 'create');
                    submit_center('create', 'Create Table');
                } else {
                    hidden('action', 'update');
                    submit_center('update', 'Update Configuration');
                }
                end_form();
	}
	function handle_new_inventory()
	{
		//display_notification( __method__ . ":" . __LINE__  );
	        if (isset($_SESSION['InventoryItems']))
	        {
	                $_SESSION['InventoryItems']->clear_items();
	                unset ($_SESSION['InventoryItems']);
	        }
		$this->create_cart();
		$_SESSION['InventoryItems'] = new items_cart(ST_Inventory);
	        $_POST['InventoryDate'] = new_doc_date();
	        if (!is_date_in_fiscalyear($_POST['InventoryDate']))
	                $_POST['InventoryDate'] = end_fiscalyear();
	        $_SESSION['InventoryItems']->tran_date = $_POST['InventoryDate'];
	}
	function init_tables_form()
	{
            	display_notification("init tables form");
		$this->call_table( 'init_tables_completed_form', "Init Tables" );
	}

	function init_tables_completed_form()
	{
		$createdcount = 0;

		$this->create_table_inventory_last_performed();
		$createdcount++;

     		display_notification("init tables complete form created " . $createdcount . " tables");
	}
	function create_table_inventory_last_performed()
	{
		$table_details = array();
		$fields_array = array();
		$fields_array[] = array('name' => 'stock_id', 'type' => 'varchar(32)' );
		$fields_array[] = array('name' => 'location', 'type' => 'varchar(32)' );
		$fields_array[] = array('name' => 'inventory_date', 'type' => 'timestamp', 'null' => 'NOT NULL', 'default' => 'current_timestamp' );
		//$table_details['tablename'] = TB_PREF . "inventory_last_performed";
		$table_details['tablename'] = $this->company_prefix . "inventory_last_performed";
		$table_details['index'][0] = array( 'keyname' => "item-location", 'columns' => "stock_id, location", 'type' => 'unique' );

		$this->table_interface->table_details = $table_details;
		$this->table_interface->fields_array = $fields_array;
		$this->table_interface->create_table( $table_details, $fields_array );
	}
	function record_last_inv_date( $stock_id )
	{
		//Record the fact we did an inventory count for an item for a location
		//$stock_id
		//$this->location,
		//$this->document_date, 
		$sql = "replace into " . $this->company_prefix . "inventory_last_performed( stock_id, location, inventory_date ) values ( '" . $stock_id . "', '" . $this->from_location . "', now() )";
		//$sql = "replace into " . $this->company_prefix . "inventory_last_performed( stock_id, location, inventory_date ) values ( '" . $stock_id . "', '" . $this->location . "', '" . $this->document_date ."')";
        	$res = db_query($sql, "Record last inventory failed");
		
	}
	function process()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$trans_no = get_next_trans_no(ST_LOCTRANSFER);
		display_notification( "From " . $this->from_location . " to " . $this->to_location );
		if( isset( $this->line_items ) )
		{
			foreach( $this->line_items as $item )
			{
				//If the count equals QOH no point doing a transfer
				if(  $item['quantity'] != 0 )
				{
												//from, to
					add_stock_transfer_item($trans_no, $item['stock_id'],$this->from_location, $this->to_location,
						$this->document_date, $this->trans_type, $this->reference, $item['quantity'] );
				}
				//Record the fact we did a count of this item
				$this->record_last_inv_date( $item['stock_id'] );
			}
	
		        new_doc_date($this->document_date);
			unset ($this->line_items );
			$this->line_items = array();	//copy_to_session throwing error because of invalid item in foreach...
			$this->copy_to_session();
		}
        	//meta_forward($_SERVER['PHP_SELF'], "AddedID=$trans_no");

	}
	function process_form()
	{
		//display_notification( __method__ . ":" . __LINE__  );
		$this->title = "Process Inventory Transfer";
  		$_SESSION['page_title'] = _($help_context = $this->title);
                start_form();
		//display_notification( __LINE__ . " Process Form" );
		$this->reference = 'auto';
		if( $this->can_process() )
			$this->process();
		else
			display_error( "Can't process :( " );
		end_form();
	}
	function display_adjustment_items($title, $doEdit = TRUE, $showStock = FALSE, $action = "inventory" )
	{
	        display_heading($title);
	    	div_start('items_table');
	        start_table(TABLESTYLE, "width=80%");
		$th = array(_("Item Code"), _("Item Description"), _("Quantity"), _("Unit"));
		//We should only have showStock OR doEdit, but you never know
		if( $showStock )
		{
	        									$th[] = "QOH"; $th[] = "Diff";
		}
		if( $doEdit )
		{
	        									$th[] = ""; $th[] = "";
		}
		$linecount = count($this->line_items);
	        if ( $linecount )
		{
			echo "Line Count: " . $linecount;
		}
		table_header($th);
		$total = 0;
		$k = 0;  //row colour counter
	        $id = find_submit('Edit');
		$line_no = 0;
	       	if ( $linecount )
		{
	        	foreach ($this->line_items as $stock_item)
		        {
		
		                //$total += ($stock_item->standard_cost * $stock_item->counted);
		
		                if ($id != $line_no)
		                {
				/*
		                        if (in_array($stock_item->stock_id, $low_stock))
		                                start_row("class='stockmankobg'");      // notice low stock status
		                        else
				*/
					if( $stock_item['stock_id'] != null )
					{
		                                alt_table_row_color($k);
		
			                        view_stock_status_cell($stock_item['stock_id']);
						if( isset( $stock_item['item_description'] ) )
			                        	label_cell($stock_item['item_description']);
						else
			                        	label_cell( "" );
			                	qty_cell($stock_item['counted'], false, get_qty_dec($stock_item['stock_id']));
						if( isset( $stock_item['units'] ) )
			                        	label_cell($stock_item['units']);
						else
							label_cell( "" );

						if( "inventory" == $action )
						{
							if( isset( $stock_item['qoh'] ) )
			                			$stock_item['quantity'] = $stock_item['counted'] - $stock_item['qoh'];
							else
			                			$stock_item['quantity'] = $stock_item['counted'];
							$this->line_items[$line_no]['quantity'] = -$stock_item['quantity'];
						}
						else if( "xfer" == $action )
						{
							$this->line_items[$line_no]['quantity'] = $stock_item['qoh'];
						}
						else
						{
							$this->line_items[$line_no]['quantity'] = 0;
						}

						if( $showStock )
						{
							if( isset( $stock_item['qoh'] ) )
			                        		label_cell($stock_item['qoh']);
							else
			                        		label_cell( "" );
			                		qty_cell($stock_item['quantity'], false, get_qty_dec($stock_item['stock_id']));
						}

						if( $doEdit )
						{	
									//name, value, title
			                        	edit_button_cell("Edit$line_no", _("Edit"), _('Edit document line' . $line_no));
			                        	delete_button_cell("Delete$line_no", _("Delete"), _('Remove line ' . $line_no . 'from document'));
						}
			                        end_row();
						$line_no++;
					}
		                }
		                else
		                {
		                        $this->adjustment_edit_item_controls($line_no);
		                }
		        }
		}
	
	        if ($id == -1 AND $doEdit)
	                $this->adjustment_edit_item_controls(0);
	    	end_table();
/*
 *Something like this to indicate over/unders
	        if ($low_stock)
	                display_note(_("Marked items have insufficient quantities in stock as on day of adjustment."), 0, 1, "class='stockmankofg'");
 */
	        div_end();
	}
	/*Not currently called?*/
	function display_inventory_summary($title, &$inventory, $editable_items=false)
	{
		//display_notification( __method__ . ":" . __LINE__  );

	        display_heading($title);
	
	    div_start('items_table');
	        start_table(TABLESTYLE, "colspan=7 width=90%");
	        $th = array(_("Item Code"), _("Item Description"), _("Quantity"), _("Unit"), "");
	
	        if ($inventory->trans_no == 0) {
	        unset( $th[3] );
	        }
	
	        if ( count($this->line_items) )
	             $th[]= '';
	
	        table_header($th);
	
	        $total = 0;
	        $k = 0;  //row colour counter
	
	        $id = find_submit('Edit');
	
	        $low_stock = $inventory->check_qoh($_POST['InventoryDate'], $_POST['location']);
	        foreach ($inventory->get_items() as $line_no=>$stock_item)
	        {
	
	                $line_total = round($stock_item->quantity_dispatched * $stock_item->price * (1 - $stock_item->discount_percent),
	                   user_price_dec());
	
	                $qoh_msg = '';
	                if (!$editable_items || $id != $line_no)
	                {
	                        if (in_array($stock_item->stock_id, $low_stock))
	                                start_row("class='stockmankobg'");      // notice low stock status
	                        else
	                                alt_table_row_color($k);
	
	                        view_stock_status_cell($stock_item->stock_id);
	                        //label_cell($stock_item->item_description, "nowrap" );
	                        label_cell($stock_item->item_description );
	                        $dec = get_qty_dec($stock_item->stock_id);
	                        if ($inventory->trans_no!=0)
	                                qty_cell($stock_item->quantity_done, false, $dec);
	
	                        label_cell($stock_item->units);
	
	                        if ($editable_items)
	                        {
	                                edit_button_cell("Edit$line_no", _("Edit"),
	                                _('Edit document line'));
	                                delete_button_cell("Delete$line_no", _("Delete"),
	                                _('Remove line from document'));
	                        }
	                        end_row();
	                }
	                else
	                {
	                        //sales_inventory_item_controls($inventory, $k,  $line_no);
	                }
	
	                $total += $line_total;
	        }
	
	        if ($id==-1 && $editable_items)
	                //sales_inventory_item_controls($inventory, $k);
			$this->adjustment_edit_item_controls($line_no=-1);

	
	        $colspan = 6;
	        if ($inventory->trans_no!=0)
	                ++$colspan;
	        start_row();
	        submit_cells('update', _("Update"), "colspan=2 align='center'", _("Refresh"), true);
	        end_row();
	
	        end_table();
/*
	        if ($low_stock)
	                display_note(_("Marked items have insufficient quantities in stock as on day of delivery."), 0, 1, "class='stockmankofg'");
*/
	
	    div_end();
	}

	
	function adjustment_edit_item_controls($line_no=-1)
	{
	        global $Ajax;
	        start_row();
		//display_notification( __LINE__ . " DEBUG adj_edit_item_controls" );
	
	        $dec2 = 0;
		$amount = 1;
		$units = "ea";
	        $id = find_submit('Edit');
		if( $id >= 0 )
		{
			//We are editing a line item
			$stock_id = $this->line_items[$id]['stock_id'];
		//	display_notification( __LINE__ . " DEBUG Editid " . $id . " for item " . $stock_id );
		}
	        if ($line_no != -1 && $line_no == $id)
	        {
			//Editing THIS item.
	                hidden('stock_id', $stock_id);
		        view_stock_status_cell($stock_id);
	                label_cell($this->line_items[$id]['item_description'], 'nowrap');
	                hidden('LineNo', $line_no);
			//quantity cell not in original...
/*
			display_notification( __LINE__ . " Tried setting counted cell " );
			small_qty_cells(null, 'counted', $this->line_items[$id]['counted'], null, null, 1);
	                set_focus('counted');
*/
			if( isset( $this->line_items[$id]['counted'] ) )
				$amount = $this->line_items[$id]['counted'];
			if( isset( $this->line_items[$id]['units'] ) )
	        		$units = $this->line_items[$id]['units'];
	        }
	        else
	        {
			//Not editing an existing line item (lineno was passed in -1 from calling routine
			//and/or the Edit# isn't the same.
			//display_notification( __LINE__ . " DEBUG Blank (new) item " );
	        	stock_costable_items_list_cells(null, 'stock_id', null, false, false);
	                if (list_updated('stock_id')) 
			{
	                            $Ajax->activate('counted');
	                }
		small_qty_cells(null, 'counted', $amount, null, null, 1);
	       	label_cell($units);
	        $Ajax->activate('items_table');
	        $Ajax->activate('items_table_buttons');
	        if ($id != -1)
	        {
	                button_cell('UpdateItem', _("Update"),
	                                _('Confirm changes'), ICON_UPDATE);
	                button_cell('CancelItemChanges', _("Cancel"),
	                                _('Cancel changes'), ICON_CANCEL);
	                hidden('LineNo', $line_no);
	                set_focus('counted');
	        }
	        else
	        {
	                submit_cells('AddItem', _("Add Item"), "colspan=2",
	                    _('Add new item to document'), true);
	        }
	
	        end_row();
	}
	function adjustment_options_controls()
	{
	}
	function table_memo_field()
	{
	          echo "<br>";
	          start_table();
	          textarea_row(_("Memo"), 'memo_', null, 50, 3);
	          end_table(1);
	}
	function processing_start()
	{
	    $this->page_processing(false);
	    $this->processing_end();
	    $_SESSION['Processing'] = $_SERVER['PHP_SELF'];
	}
	
	function processing_end()
	{
	        $this->page_processing(true);
	    unset($_SESSION['Processing']);
	}
	/*not currently called*/	
	function confirm_dialog($submit, $msg) {
	        if (find_post($submit)) {
	                display_warning($msg);
	                br();
	                submit_center_first('DialogConfirm', _("Proceed"), '', true);
	                submit_center_last('DialogCancel', _("Cancel"), '', 'cancel');
	                return 0;
	        } else
	                return get_post('DialogConfirm', 0);
	}
	
	function page_processing($msg = false)
	{
		/*
	        	Block menu/shortcut links during transaction procesing.
		*/
	        global $Ajax;
	
	        if ($msg === true)
	                $msg = _('Entered data has not been saved yet.\nDo you want to abandon changes?');
	
	        $js = "_validate._processing=" . (
	                $msg ? '\''.strtr($msg, array("\n"=>'\\n')) . '\';' : 'null;');
	        if (in_ajax()) {
	                $Ajax->addScript(true, $js);
	        } else
	                add_js_source($js);
	}
	
	function page_modified($status = true)
	{
	        global $Ajax;
	
	        $js = "_validate._modified=" . ($status ? 1:0).';';
	        if (in_ajax()) {
	                $Ajax->addScript(true, $js);
	        } else
	                add_js_source($js);
		//header( "Location: " . $_SERVER['REQUEST_URI'] );
		echo '<script>parent.window.location.reload(true);</script>';
	}


}
?>
