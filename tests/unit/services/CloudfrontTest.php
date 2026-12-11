<?php

/**
 * @copyright Copyright (c) Chris Dyer
 */

namespace dyerc\fluxtests\unit\services;

use Aws\CloudFront\CloudFrontClient;
use Aws\CommandInterface;
use Aws\Result;
use craft\test\TestCase;
use dyerc\flux\Flux;
use dyerc\flux\services\Cloudfront;
use GuzzleHttp\Promise\Create;
use UnitTester;

class CloudfrontTest extends TestCase
{
    /**
     * @var UnitTester
     */
    protected $tester;

    public function testBatchesUpInvalidationRequests()
    {
        Flux::$plugin->settings->cloudFrontDistributionId = 'distribution';

        $commands = [];

        $mockClient = new CloudFrontClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => false,
            'handler' => function (CommandInterface $command) use (&$commands) {
                $commands[] = $command;

                return Create::promiseFor(new Result);
            },
        ]);

        Flux::getInstance()->set('cloudfront', $this->make(Cloudfront::class, [
            'client' => function () use ($mockClient) {
                return $mockClient;
            },
        ]));

        Flux::getInstance()->cloudfront->invalidateCache(['1.jpg', '2.jpg', '3.jpg', '4.jpg'], 2);

        $this->assertCount(2, $commands);
        $this->assertSame('CreateInvalidation', $commands[0]->getName());
        $this->assertSame(['1.jpg', '2.jpg'], $commands[0]['InvalidationBatch']['Paths']['Items']);
        $this->assertSame(['3.jpg', '4.jpg'], $commands[1]['InvalidationBatch']['Paths']['Items']);
    }
}
