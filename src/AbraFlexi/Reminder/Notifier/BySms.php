<?php

declare(strict_types=1);

/**
 * This file is part of the AbraFlexi Reminder package
 *
 * https://github.com/VitexSoftware/abraflexi-reminder
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace AbraFlexi\Reminder\Notifier;

use AbraFlexi\Reminder\SmsByGnokii;
use AbraFlexi\Reminder\SmsByHuaweiApi;
use AbraFlexi\Reminder\SmsBySshGnokii;
use AbraFlexi\Reminder\Upominac;
use AbraFlexi\Reminder\Upominka;
use Ease\Sand;

/**
 * AbraFlexi - Remind by SMS class.
 *
 * @author     Vítězslav Dvořák <info@vitexsoftware.cz>
 * @copyright  2018-2020 Spoje.Net, Vitex Software
 *
 * @no-named-arguments
 */
class BySms extends Sand
{
    public array $result = [];
    private string $message = '';

    /**
     * eMail notification.
     *
     * @param int   $score weeks of due
     * @param array $debts array of debts by current customer
     */
    public function __construct(Upominac $reminder, int $score, array $debts)
    {
        $this->setObjectName();
        $result = false;
        $noContact = false;

        if (\Ease\Shared::cfg('SMS_ENGINE', false)) {
            if ($reminder->customer->getAdresar()->getAnyPhoneNumber()) {
                $this->compile($score, $reminder->customer, $debts);

                $message = $this->message;

                switch (\Ease\Shared::cfg('SMS_ENGINE')) {
                    case 'gnokii':
                        $smsEngine = new SmsByGnokii($reminder->customer->getAdresar(), $message);

                        break;
                    case 'huaweiapi':
                        $smsEngine = new SmsByHuaweiApi($reminder->customer->getAdresar(), $message);

                        break;
                    case 'sshgnokii':
                        $smsEngine = new SmsBySshGnokii($reminder->customer->getAdresar(), $message);

                        break;

                    default:
                        $smsEngine = null;

                        break;
                }

                if (null !== $smsEngine) {
                    $result = $smsEngine->result;

                    if (($score > 0) && ($score < 4) && $result) {
                        // Send ONLY id and label. Calling sync() without data would PUT the whole
                        // record (reloaded after a previous sync), which makes AbraFlexi turn empty
                        // columns like splatDny / limitPoSplatDny into 0.
                        $adresar = $reminder->customer->getAdresar();
                        $reminder->addStatusMessage(sprintf(_('Set Label %s '), 'UPOMINKA'.$score), $adresar->sync(['id' => $adresar->getRecordIdent(), 'stitky' => 'UPOMINKA'.$score]) ? 'success' : 'error');
                    }
                }
            } else {
                $noContact = true;
                $message = sprintf(_('Client %s without phone neumber %s !!!'), $reminder->customer->getAdresar()->getDataValue('nazev'), $reminder->customer->getAdresar()->getApiURL());
                $this->addStatusMessage($message, 'warning');
            }

            $this->result = ['sent' => $result, 'message' => $message, 'noContact' => $noContact];
        }
    }

    /**
     * Compile SMS reminder.
     *
     * @param int                        $score
     * @param \AbraFlexi\Bricks\Customer $customer
     * @param array                      $clientDebts
     *
     * @return string
     */
    public function compile($score, $customer, $clientDebts): bool
    {
        $result = true;
        $nazev = $customer->getAdresar()->getDataValue('nazev');
        $upominka = new Upominka();

        switch ($score) {
            case 1:
                $upominka->loadTemplate('prvniUpominka');

                break;
            case 2:
                $upominka->loadTemplate('druhaUpominka');

                break;
            case 3:
                $upominka->loadTemplate('pokusOSmir');

                break;

            default:
                $upominka->loadTemplate('inventarizace');
        }

        $dnes = new \DateTime();
        $subject = $upominka->getDataValue('hlavicka').' ke dni '.$dnes->format('d.m.Y');
        $heading = $upominka->getDataValue('uvod').' '.$nazev."\n".$upominka->getDataValue('textNad')."\n".Upominac::formatTotals(Upominka::getSums($clientDebts));
        $this->message = $subject.':'.$heading;

        return $result;
    }
}
