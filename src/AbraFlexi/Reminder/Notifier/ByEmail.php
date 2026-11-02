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

use AbraFlexi\Bricks\Customer;
use AbraFlexi\Code;
use AbraFlexi\FakturaVydana;
use AbraFlexi\Formats;
use AbraFlexi\Reminder\CompanyLogo;
use AbraFlexi\Reminder\RemindMailer;
use AbraFlexi\Reminder\Upominac;
use AbraFlexi\Reminder\Upominka;
use Ease\Html\DivTag;
use Ease\Html\HrTag;
use Ease\Html\PTag;
use Ease\Html\TableTag;
use Ease\Html\TdTag;
use Ease\Html\TrTag;
use Ease\Sand;

/**
 * AbraFlexi - Remind by eMail class.
 *
 * @author     Vítězslav Dvořák <info@vitexsoftware.cz>
 * @copyright  2018-2025 Spoje.Net
 *
 * @no-named-arguments
 */
class ByEmail extends Sand implements \AbraFlexi\Reminder\notifier
{
    public array $result = [];

    /**
     * True when the customer has no e-mail address to notify.
     */
    public bool $noContact = false;
    public RemindMailer $mailer;
    public FakturaVydana $invoicer;
    private \AbraFlexi\Adresar $firmer;

    /**
     * eMail notification.
     */
    public function __construct(\AbraFlexi\Reminder\Upominac $reminder, int $score, array $debts)
    {
        $result = false;
        $this->setObjectName();

        if ($this->compile($score, $reminder->customer, $debts)) {
            $result = $this->send();

            if ($result) {
                $adresar = $reminder->customer->getAdresar();
                // Send only id and label so no other column is touched
                $labelUpdated = $adresar->sync([
                    'id' => $adresar->getRecordIdent(),
                    'stitky' => 'UPOMINKA'.$score,
                ]);

                if ($labelUpdated) {
                    $message = sprintf(_('Set Label %s '), 'UPOMINKA'.$score);
                } else {
                    $message = sprintf(_('Set Label %s failed'), 'UPOMINKA'.$score);
                }

                $reminder->addStatusMessage($message, $labelUpdated ? 'success' : 'error');
            } else {
                $message = _('Remind by mail was not sent');
                $this->addStatusMessage($message, 'warning');
            }
        } else {
            $message = _('Remind mail was not created');
            $this->addStatusMessage($message, 'warning');
        }

        $this->result = ['sent' => $result, 'message' => $message, 'noContact' => $this->noContact];
    }

    /**
     * Compile Reminder message with its contents.
     *
     * @param int      $score    Weeks after due date
     * @param Customer $customer
     */
    public function compile(int $score, $customer, array $clientDebts): bool
    {
        $result = false;
        $email = $customer->getAdresar()->getNotificationEmailAddress();
        $nazev = $customer->getAdresar()->getDataValue('nazev');
        $this->invoicer = new FakturaVydana();

        $this->firmer = $customer->getAdresar();

        if (empty($email) === false) {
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
                    $lastInvDays = Upominac::getDaysToLastInventarization($clientDebts);

                    if ($lastInvDays < 14) {
                        $this->addStatusMessage(
                            sprintf(
                                _('Last  remind / inventarization for %s send before %d days; skipping'),
                                Code::strip((string) $customer),
                                $lastInvDays,
                            ),
                            'debug',
                        );

                        return false;
                    }

                    $upominka->loadTemplate('inventarizace');
            }

            $dnes = new \DateTime();
            $subject = $upominka->getDataValue('hlavicka')._(' to day ').$dnes->format('d.m.Y');

            $this->mailer = new RemindMailer($email, $subject);

            $heading = new DivTag($upominka->getDataValue('uvod').' '.$nazev);

            if (strtolower(\Ease\Shared::cfg('ADD_LOGO', '')) === 'true') {
                $headingTableRow = new TrTag();
                $headingTableRow->addItem(new TdTag($heading));
                $logo = new CompanyLogo([
                    'align' => 'right',
                    'id' => 'companylogo',
                    'height' => '50',
                    'title' => _('Company logo'),
                ]);
                $headingTableRow->addItem(new TdTag(
                    $logo,
                    ['width' => '200px'],
                ), );
                $headingTable = new TableTag(
                    $headingTableRow,
                    ['width' => '100%'],
                );
                $this->mailer->addItem($headingTable);
            } else {
                $this->mailer->addItem($heading);
            }

            $this->mailer->addItem(new PTag());
            $this->mailer->addItem(new DivTag(nl2br($upominka->getDataValue('textNad'))));
            $debtsTable = new TableTag(
                null,
                ['class' => 'greyGridTable'],
            );
            $debtsTable->addRowHeaderColumns([
                _('Code'),
                _('var. sym.'),
                _('Amount'),
                _('Currency'),
                _('Due Date'),
                _('overdue days'),
            ]);

            foreach ($clientDebts as $debt) {
                $currency = Code::strip((string) $debt['mena']);
                $amount = Upominka::debtAmount($debt);

                $debtsTable->addRowColumns([
                    $debt['kod'],
                    $debt['varSym'],
                    Upominka::formatCurrency($amount),
                    $currency,
                    $debt['datSplat']->format('d.m.Y'),
                    FakturaVydana::overdueDays($debt['datSplat']),
                ]);
            }

            $debtsTable->addRowFooterColumns(['', _('Total'), Upominac::formatTotals(Upominka::getSums($clientDebts))]);
            $this->mailer->addItem(new PTag('<br clear="all"/>'));
            $this->mailer->addItem($debtsTable);
            $this->mailer->addItem(new PTag('<br clear="all"/>'));
            $this->mailer->addItem(new DivTag(nl2br($upominka->getDataValue('textPod'))));
            $this->mailer->addItem(new PTag('<br clear="all"/>'));
            $this->mailer->addItem(new HrTag());
            $this->mailer->addItem(new DivTag(nl2br($upominka->getDataValue('zapati'))));

            if (\Ease\Shared::cfg('QR_PAYMENTS')) {
                $this->mailer->addItem(Upominka::qrPayments($clientDebts));
            }

            $this->addAttachments($clientDebts);
            $this->mailer->addItem(new PTag(new \Ease\Html\SmallTag(new \Ease\Html\ATag('https://github.com/VitexSoftware/abraflexi-reminder', \Ease\Shared::appName()).' v'.\Ease\Shared::appVersion())));
            $result = true;
        } else {
            $this->noContact = true;
            $this->addStatusMessage(sprintf(_('Client %s without email %s !!!'), $nazev, $this->firmer->getApiURL()), 'error');
        }

        return $result;
    }

    /**
     * Attach PDF and ISDOC invoices.
     *
     * @param array $clientDebts
     */
    public function addAttachments($clientDebts): void
    {
        $maxMailSize = (int) \Ease\Shared::cfg('MAX_MAIL_SIZE', 0);

        foreach ($clientDebts as $debtCode => $debt) {
            if ($maxMailSize && ($this->mailer->getCurrentMailSize() > $maxMailSize)) {
                $this->mailer->addStatusMessage(sprintf(_('Not enough space in this mail for attaching %s '), $debtCode), 'warning');

                continue;
            }

            if (\array_key_exists('evidence', $debt)) {
                $this->invoicer->setEvidence($debt['evidence']);
            }

            $this->invoicer->setMyKey(Code::ensure($debt['kod']));
            $this->mailer->addFile(
                $this->invoicer->downloadInFormat('pdf', '/tmp/'),
                Formats::$formats['PDF']['content-type'],
            );
            $this->mailer->addFile(
                $this->invoicer->downloadInFormat('isdocx', '/tmp/'),
                Formats::$formats['ISDOCx']['content-type'],
            );
        }
    }

    /**
     * Send Email Remind.
     *
     * @return bool
     */
    public function send()
    {
        return $this->mailer->send();
    }
}
