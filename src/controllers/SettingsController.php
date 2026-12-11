<?php

/**
 * @copyright Copyright (c) Chris Dyer
 */

namespace dyerc\flux\controllers;

use Aws\CloudFront\CloudFrontClient;
use Aws\S3\S3Client;
use Craft;
use craft\helpers\App;
use craft\helpers\ArrayHelper;
use craft\web\Controller;
use dyerc\flux\Flux;
use yii\web\Response;

class SettingsController extends Controller
{
    public function actionEdit(): ?Response
    {
        $this->requireAdmin(false);
        $settings = Flux::$plugin->settings;

        if (Craft::$app->request->getParam('wizard')) {
            return $this->renderTemplate('flux/_wizard', [
                'settings' => $settings,
                'config' => Craft::$app->getConfig()->getConfigFromFile('flux'),
            ]);
        } else {
            return $this->renderTemplate('flux/_settings', [
                'settings' => $settings,
                'config' => Craft::$app->getConfig()->getConfigFromFile('flux'),
            ]);
        }
    }

    public function actionSave(): ?Response
    {
        $this->requireAdmin();
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        $postedSettings = $request->getBodyParam('settings', []);

        if (($postedSettings['bucketSelectionMode'] ?? null) === 'manual') {
            if (isset($postedSettings['manualBucket'])) {
                $postedSettings['awsBucket'] = ArrayHelper::remove($postedSettings, 'manualBucket');
            }

            if (isset($postedSettings['manualRegion'])) {
                $postedSettings['awsRegion'] = ArrayHelper::remove($postedSettings, 'manualRegion');
            }
        } else {
            unset($postedSettings['manualBucket'], $postedSettings['manualRegion']);
        }

        if (($postedSettings['distributionSelectionMode'] ?? null) === 'manual') {
            if (isset($postedSettings['manualCloudFrontDistributionId'])) {
                $postedSettings['cloudFrontDistributionId'] = ArrayHelper::remove($postedSettings, 'manualCloudFrontDistributionId');
            }

            if (isset($postedSettings['manualCloudfrontDomain'])) {
                $postedSettings['cloudFrontDomain'] = ArrayHelper::remove($postedSettings, 'manualCloudfrontDomain');
            }
        } else {
            unset($postedSettings['manualCloudFrontDistributionId'], $postedSettings['manualCloudfrontDomain']);
        }

        $settings = Flux::$plugin->settings;
        $reinstallRequired = $settings->configurationReinstallRequired($postedSettings);
        $settings->setAttributes($postedSettings, false);

        if (!Craft::$app->getPlugins()->savePluginSettings(Flux::$plugin, $settings->getAttributes())) {
            Craft::$app->getSession()->setError(Craft::t('flux', 'Couldn’t save plugin settings.'));

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('flux', 'Plugin settings saved.'));

        Craft::$app->getSession()->addFlash('flux-reinstall', $reinstallRequired);

        return $this->redirectToPostedUrl();
    }

    public function actionWizardTest(): ?Response
    {
        $this->requireAdmin();
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        $postedSettings = $request->getBodyParam('settings', []);

        $settings = clone Flux::$plugin->settings;
        $settings->awsBucket = ArrayHelper::remove($postedSettings, 'manualBucket', $settings->awsBucket);
        $settings->cloudFrontDistributionId = ArrayHelper::remove($postedSettings, 'manualCloudFrontDistributionId', $settings->cloudFrontDistributionId);
        $settings->setAttributes($postedSettings, false);

        $session = Craft::$app->getSession();
        if (!$settings->validate()) {
            $session->setError(Craft::t('flux', 'Couldn’t save plugin settings.'));

            return $this->redirect('settings/plugins/flux?wizard=1');
        }

        $clientConfig = [
            'version' => 'latest',
            'region' => 'us-east-1',
            'credentials' => [
                'key' => App::parseEnv($settings->awsAccessKeyId),
                'secret' => App::parseEnv($settings->awsSecretAccessKey),
            ],
        ];

        $bucketReady = false;
        $distributionReady = false;
        try {
            foreach (Flux::$plugin->s3->getBuckets(new S3Client($clientConfig)) as $bucket) {
                if ($bucket['bucket'] === App::parseEnv($settings->awsBucket)) {
                    $settings->awsRegion = $bucket['region'];
                    $bucketReady = true;
                    break;
                }
            }

            foreach (Flux::$plugin->cloudfront->getDistributions(new CloudFrontClient($clientConfig)) as $distro) {
                if ($distro['id'] === App::parseEnv($settings->cloudFrontDistributionId)) {
                    $settings->cloudFrontDomain = $distro['domain'];
                    $distributionReady = true;
                    break;
                }
            }
        } catch (\Exception $e) {
            Craft::warning('Flux AWS setup verification failed: '.$e::class, __METHOD__);
        }

        if (!$bucketReady) {
            $session->setError(Craft::t('flux', 'Unable to access S3 bucket'));
        } elseif (!$distributionReady) {
            $session->setError(Craft::t('flux', 'Unable to access CloudFront distribution'));
        } elseif (!Craft::$app->getPlugins()->savePluginSettings(Flux::$plugin, $settings->getAttributes())) {
            $session->setError(Craft::t('flux', 'Couldn’t save plugin settings.'));
        } else {
            return $this->redirect('settings/plugins/flux?wizard=ready');
        }

        return $this->redirect('settings/plugins/flux?wizard=1');
    }
}
