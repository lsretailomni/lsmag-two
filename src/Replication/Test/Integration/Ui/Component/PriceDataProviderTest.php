<?php
declare(strict_types=1);

namespace Ls\Replication\Test\Integration\Ui\Component;

use \Ls\Core\Model\LSR;
use \Ls\Replication\Cron\ReplEcommPricesTask;
use \Ls\Replication\Test\Fixture\FlatDataReplication;
use \Ls\Replication\Test\Integration\AbstractIntegrationTest;
use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Fixture\Config;
use Magento\TestFramework\Fixture\DataFixture;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PriceDataProviderTest extends AbstractDataProvider
{
    public const DATA_SOURCE_NAME = 'ls_repl_grids_item_price_data_source';
    public const PRIMARY_FIELD_NAME = 'repl_price_id';
    public const REQUEST_FIELD_NAME = 'id';
    public const SEARCH_FIELD_NAME = 'ItemId';

    public function getSearchFieldName()
    {
        return self::SEARCH_FIELD_NAME;
    }

    public function getSearchFieldValue()
    {
        return AbstractIntegrationTest::SAMPLE_SIMPLE_ITEM_ID;
    }

    public function getDataSourceName()
    {
        return self::DATA_SOURCE_NAME;
    }

    public function getPrimaryFieldName()
    {
        return self::PRIMARY_FIELD_NAME;
    }

    public function getRequestFieldName()
    {
        return self::REQUEST_FIELD_NAME;
    }

    #[
        Config(LSR::SC_SERVICE_ENABLE, AbstractIntegrationTest::ENABLED, 'store', 'default'),
        Config(LSR::SC_SERVICE_BASE_URL, AbstractIntegrationTest::CS_URL, 'store', 'default'),
        Config(LSR::SC_SERVICE_STORE, AbstractIntegrationTest::CS_STORE, 'store', 'default'),
        Config(LSR::SC_SERVICE_VERSION, AbstractIntegrationTest::CS_VERSION, 'store', 'default'),
        Config(LSR::SC_SERVICE_BASE_URL, AbstractIntegrationTest::CS_URL, 'website'),
        Config(LSR::SC_SERVICE_ENABLE, AbstractIntegrationTest::ENABLED, 'website'),
        Config(LSR::SC_SERVICE_STORE, AbstractIntegrationTest::CS_STORE, 'website'),
        Config(LSR::SC_SERVICE_VERSION, AbstractIntegrationTest::CS_VERSION, 'website'),
        Config(LSR::SC_REPLICATION_DEFAULT_BATCHSIZE, AbstractIntegrationTest::DEFAULT_BATCH_SIZE),
        Config(LSR::SC_SERVICE_DEBUG, AbstractIntegrationTest::ENABLED, 'website'),
        // Prices come from LS Central sales prices (LineNumber 0, no price list), so the legacy unique key is needed
        Config(LSR::SC_REPLICATION_USE_SALES_PRICE, '1', 'website'),
        DataFixture(
            FlatDataReplication::class,
            [
                'job_url' => ReplEcommPricesTask::class,
                'scope'   => ScopeInterface::SCOPE_WEBSITE
            ]
        )
    ]
    public function testData()
    {
        $this->assertDataExists();
    }

    #[
        DataProvider('getDataByIdProvider'),
        Config(LSR::SC_SERVICE_ENABLE, AbstractIntegrationTest::ENABLED, 'store', 'default'),
        Config(LSR::SC_SERVICE_BASE_URL, AbstractIntegrationTest::CS_URL, 'store', 'default'),
        Config(LSR::SC_SERVICE_STORE, AbstractIntegrationTest::CS_STORE, 'store', 'default'),
        Config(LSR::SC_SERVICE_VERSION, AbstractIntegrationTest::CS_VERSION, 'store', 'default'),
        Config(LSR::SC_SERVICE_BASE_URL, AbstractIntegrationTest::CS_URL, 'website'),
        Config(LSR::SC_SERVICE_ENABLE, AbstractIntegrationTest::ENABLED, 'website'),
        Config(LSR::SC_SERVICE_STORE, AbstractIntegrationTest::CS_STORE, 'website'),
        Config(LSR::SC_SERVICE_VERSION, AbstractIntegrationTest::CS_VERSION, 'website'),
        Config(LSR::SC_REPLICATION_DEFAULT_BATCHSIZE, AbstractIntegrationTest::DEFAULT_BATCH_SIZE),
        Config(LSR::SC_SERVICE_DEBUG, AbstractIntegrationTest::ENABLED, 'website'),
        // Prices come from LS Central sales prices (LineNumber 0, no price list), so the legacy unique key is needed
        Config(LSR::SC_REPLICATION_USE_SALES_PRICE, '1', 'website'),
        DataFixture(
            FlatDataReplication::class,
            [
                'job_url' => ReplEcommPricesTask::class,
                'scope'   => ScopeInterface::SCOPE_WEBSITE
            ]
        )
    ]
    public function testFilteredData(array $filterData)
    {
        $data = $this->applyFilterToData($filterData);
        $this->assertGreaterThanOrEqual(1, $data['totalRecords']);
        $this->assertGreaterThanOrEqual(1, $data['items']);
        $this->assertEquals($filterData['value'], $data['items'][0][self::SEARCH_FIELD_NAME]);
    }
}
