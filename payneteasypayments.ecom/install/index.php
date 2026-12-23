<?php

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;

IncludeModuleLangFile(__FILE__);

class payneteasypayments_ecom extends CModule
{
    var $MODULE_ID = 'payneteasypayments.ecom';
    var $MODULE_SALE = 'payneteasypayments';
    var $MODULE_VERSION;
    var $MODULE_VERSION_DATE;
    var $MODULE_GROUP_RIGHTS = 'N';
    var $MODULE_DEBUG = 'Y';
    var $MODULE_STATUSES;

    function __construct()
    {
        $arModuleVersion = [];

        // If BX_ROOT is not defined
        if (!defined('BX_ROOT')) {
            if (file_exists($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/bx_root.php')) {
                require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/bx_root.php';
            } else {
                define('BX_ROOT', '/bitrix');
            }
        }

        include __DIR__ . '/version.php';

        if (is_array($arModuleVersion) && array_key_exists('VERSION', $arModuleVersion)) {
            $this->MODULE_VERSION = $arModuleVersion['VERSION'];
            $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        }

        $this->MODULE_NAME = Loc::getMessage('PAYNET_MODULE_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('PAYNET_MODULE_DESCRIPTION');

        $this->PARTNER_NAME = Loc::getMessage('PAYNET_MODULE_AUTHOR');
        $this->PARTNER_URI = Loc::getMessage('PAYNET_MODULE_LINK');

        $this->MODULE_STATUSES = [
            [
                'ID' => 'VP', // PAYNET Pending status
                'SORT' => 100,
                'LANG' => [
                    [
                        'LID' => 'en',
                        'NAME' => 'PAYNET: Pending'
                    ], [
                        'LID' => 'ru',
                        'NAME' => Loc::getMessage('PAYNET_ORDER_STATUS_VP')
                    ]
                ]
            ], [
                'ID' => 'VR', // PAYNET Refund
                'SORT' => 101,
                'LANG' => [
                    [
                        'LID' => 'en',
                        'NAME' => 'PAYNET: Refund'
                    ], [
                        'LID' => 'ru',
                        'NAME' => Loc::getMessage('PAYNET_ORDER_STATUS_VR')
                    ]
                ]
            ], [
                'ID' => 'VC', // PAYNET Refund
                'SORT' => 102,
                'LANG' => [
                    [
                        'LID' => 'en',
                        'NAME' => 'PAYNET: Cancel'
                    ], [
                        'LID' => 'ru',
                        'NAME' => Loc::getMessage('PAYNET_ORDER_STATUS_VC')
                    ]
                ]
            ]
        ];
    }

    function DoInstall()
    {
        global $APPLICATION;

        if (!IsModuleInstalled($this->MODULE_ID)) {
            RegisterModule($this->MODULE_ID);

            $this->InstallFiles();

            $this->InstallOrderStatus();

            $connection = \Bitrix\Main\Application::getConnection();
            $sql = "CREATE TABLE IF NOT EXISTS payneteasy_payments (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, paynet_order_id bigint unsigned NOT NULL, merchant_order_id int NOT NULL, redirect_url varchar(1024) DEFAULT NULL, final_status varchar(16) DEFAULT NULL, payment_id int DEFAULT NULL, created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP, amount decimal(18,2) DEFAULT NULL, currency char(3) DEFAULT NULL, INDEX merchant_order_id (merchant_order_id))";
            $connection->query($sql);

            // The other module tables (and the columns of a table left by an earlier version);
            // the payment requests only check them
            if (\Bitrix\Main\Loader::includeModule($this->MODULE_ID)) {
                \Paynet\Pay\PaynetHandler::upgradeSchema();
            }

            $APPLICATION->ThrowException(Loc::getMessage("PAYNET_SUCCESS_INSTALL"));

            $this->paynetLoggerInstall('Module register', 'DoInstall');
        } else {
            $APPLICATION->ThrowException(Loc::getMessage("PAYNET_ERROR_INSTALL"));

            $this->paynetLoggerInstall('Module do not register', 'DoInstall');
        }
    }

    function InstallFiles($arParams = [])
    {
        // HANDLER MOVED
        $psLinkInstallComplete = CopyDirFiles(__DIR__ . BX_ROOT, Application::getDocumentRoot() . BX_ROOT, true, true);
        $this->paynetLoggerInstall('Files copying: ' . $psLinkInstallComplete, 'InstallFiles()');
        if (!$psLinkInstallComplete) {
            echo \CAdminMessage::ShowMessage(Loc::getMessage('PAYNET_MODULE_INSTALL_HANDLER_ERROR'));
        }

        // Logotype of the payment system
        $psLinkMediaComplete = CopyDirFiles(__DIR__ . '/images', Application::getDocumentRoot() . BX_ROOT . '/images/sale/sale_payments', true, true);
        $this->paynetLoggerInstall('Media copying: ' . $psLinkMediaComplete, 'InstallFiles()');
        if (!$psLinkMediaComplete) {
            echo \CAdminMessage::ShowMessage(Loc::getMessage('PAYNET_MODULE_INSTALL_MEDIA_ERROR'));
        }

        $this->paynetLoggerInstall('Method finish', 'InstallFiles');
    }

    function InstallOrderStatus()
    {
        if (!CModule::IncludeModule("sale")) {
            $this->paynetLoggerInstall('Sale module not included', 'InstallOrderStatus');
            return false;
        }

        foreach ($this->MODULE_STATUSES as $status) {
            CSaleStatus::Add($status);
            $this->paynetLoggerInstall($status, 'InstallOrderStatus');
        }
    }

    function DoUninstall()
    {
        UnRegisterModule($this->MODULE_ID);

        $this->UnInstallFiles();

        $this->UnInstallStatuses();

        $this->UnInstallBussVal();

        // The payment attempts table is kept: it is the history of the payments, and a
        // module installed again uses it for the refunds and statuses of earlier orders

        $this->paynetLoggerInstall('Module unregister', 'DoUninstall');

        return true;
    }

    function UnInstallFiles()
    {
        // DeleteDirFilesEx() takes paths from the site root
        // Handler of the payment system
        DeleteDirFilesEx(BX_ROOT . '/modules/sale/handlers/paysystem/' . $this->MODULE_SALE . '/');
        // Logotype
        DeleteDirFilesEx(BX_ROOT . '/images/sale/sale_payments/' . $this->MODULE_SALE . '.png');
        // Customer return script
        DeleteDirFilesEx(BX_ROOT . '/tools/payneteasy_return.php');
        // Card form target for 3-D Secure
        DeleteDirFilesEx(BX_ROOT . '/tools/payneteasy_3ds.php');

        return true;
    }

    function UnInstallStatuses()
    {
        if (!CModule::IncludeModule("sale")) {
            return false;
        }

        foreach ($this->MODULE_STATUSES as $status) {
            CSaleStatus::Delete($status['ID']);
            $this->paynetLoggerInstall($status, 'UnInstallStatuses');
        }
    }

    function UnInstallBussVal()
    {
        $optionList = [
            'PAYNET_LOGIN',
            'PAYNET_CONTROL_KEY',
            'PAYNET_ENDPOINT_ID',
            'PAYNET_SANDBOX',
            'PAYNET_ORDER_STATUS',
            'PAYNET_PAYMENT_METHOD',
            'PAYNET_THREE_D_SECURE',
            'PAYNET_LIVE_URL',
            'PAYNET_SANDBOX_URL',
        ];
        foreach ($optionList as $option) {
            COption::RemoveOption('payneteasypayments.ecom', $option);
        }

        $this->paynetLoggerInstall('BusinessValue removed', 'UnInstallBussVal');
    }

    private function paynetLoggerInstall($data = null, $method = null)
    {
        $date = date('[Y-m-d H:i:s]');
        $string = "{$date} ";

        if (!empty($method)) {
            $string .= "{$method} ";
        }

        if (is_string($data)) {
            $string .= $data;
        } else if (is_array($data) || is_object($data)) {
            $string .= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $string .= 'data is empty';
        }

        $logDir = $_SERVER['DOCUMENT_ROOT'] . BX_ROOT . "/modules/payneteasypayments.ecom/logs";
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }
        // Block web access to the log files
        if (!file_exists($logDir . '/.htaccess')) {
            file_put_contents($logDir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
        }

        // A PHP file that stops at once: it cannot be downloaded from the web
        $logFile = $logDir . "/install.log.php";
        if (!is_file($logFile) || filesize($logFile) === 0) {
            $string = "<?php die(); ?>\n" . $string;
        }
        file_put_contents($logFile, $string . PHP_EOL, FILE_APPEND);
        foreach ((array)glob($logDir . '/*.log') as $old) {
            if (is_file($old) && file_put_contents($old . '.php', "<?php die(); ?>\n" . file_get_contents($old), FILE_APPEND) !== false) {
                @unlink($old);
            }
        }
    }
}