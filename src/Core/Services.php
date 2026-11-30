<?php

namespace WPDorna\Core;

use WPDorna\Api\Client;
use WPDorna\Connect\ConnectionService;
use WPDorna\Connect\Heartbeat;
use WPDorna\Import\ImportService;
use WPDorna\Media\MediaImporter;
use WPDorna\Orders\Fulfillment;
use WPDorna\Orders\InvoiceService;
use WPDorna\Orders\RetryService;
use WPDorna\Orders\StatusReporter;
use WPDorna\Publish\AttributeFactory;
use WPDorna\Publish\ProductPublisher;
use WPDorna\Publish\PublishReporter;
use WPDorna\Rest\CommandController;
use WPDorna\Storefront\OrderStatus;
use WPDorna\Storefront\Tracking;
use WPDorna\Support\Lock;
use WPDorna\Support\Logger;
use WPDorna\Sync\FullSync;
use WPDorna\Sync\IncrementalSync;
use WPDorna\Sync\ProductLinkReporter;
use WPDorna\Sync\ProductWriter;
use WPDorna\Sync\ScheduledFullSync;
use WPDorna\Sync\SingleSync;
use WPDorna\Sync\VariationDisconnect;
use WPDorna\Sync\VariationConnect;

/**
 * The plugin's collaborators, wired once. Plain composition: each class receives
 * what it needs through its constructor.
 */
class Services
{
    public $settings;
    public $connection;
    public $wizard;
    public $heartbeat;
    public $connect;
    public $scheduled;
    public $logger;
    public $lock;
    public $client;
    public $writer;
    public $product_links;
    public $full_sync;
    public $incremental;
    public $single;
    public $variation_disconnect;
    public $variation_connect;
    public $invoices;
    public $retry;
    public $importer;
    public $attributes;
    public $publisher;
    public $media;
    public $publish_reporter;
    public $fulfillment;
    public $status_reporter;
    public $tracking;
    public $order_status;
    public $rest;

    public function __construct()
    {
        $this->settings    = new Settings();
        $this->connection  = new Connection($this->settings);
        $this->wizard      = new Wizard($this->settings, $this->connection);
        $this->logger      = new Logger(function () {
            return array($this->settings->api_key());
        });
        $this->lock        = new Lock();
        $this->client      = new Client($this->settings, $this->connection);
        $this->writer      = new ProductWriter($this->logger);
        $this->product_links = new ProductLinkReporter($this->client, $this->lock);
        $this->full_sync   = new FullSync($this->client, $this->writer, $this->lock, $this->logger, $this->settings, $this->product_links);
        $this->incremental = new IncrementalSync($this->client, $this->writer, $this->full_sync, $this->lock, $this->logger, $this->product_links);
        $this->single      = new SingleSync($this->client, $this->writer, $this->product_links, $this->lock);
        $this->variation_disconnect = new VariationDisconnect($this->product_links, $this->lock);
        $this->variation_connect = new VariationConnect($this->client, $this->writer, $this->product_links, $this->lock);
        $this->invoices    = new InvoiceService($this->client, $this->lock, $this->logger);
        $this->retry       = new RetryService($this->invoices, $this->lock);
        $this->importer    = new ImportService($this->client, $this->writer, $this->logger);
        $this->heartbeat   = new Heartbeat($this->client, $this->connection, $this->settings, $this->logger);
        $this->connect     = new ConnectionService($this->client, $this->settings, $this->connection, $this->heartbeat, $this->wizard, $this->logger);
        $this->scheduled   = new ScheduledFullSync($this->settings, $this->connection, $this->full_sync, $this->logger);

        // «فروشگاه»: انتشار کالا، کانال فرمان درنا و مدیریت سفارش‌های سایت
        $this->attributes       = new AttributeFactory($this->logger);
        $this->publisher        = new ProductPublisher($this->writer, $this->attributes, $this->logger);
        $this->media            = new MediaImporter($this->logger);
        $this->publish_reporter = new PublishReporter($this->client, $this->logger);
        $this->fulfillment      = new Fulfillment($this->logger);
        $this->status_reporter  = new StatusReporter($this->client, $this->logger);
        $this->tracking         = new Tracking($this->settings);
        $this->order_status     = new OrderStatus();
        $this->rest             = new CommandController($this->settings, $this->publisher, $this->media, $this->fulfillment, $this->lock, $this->logger);
    }
}
