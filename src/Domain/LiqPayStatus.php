<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Payment statuses LiqPay reports in callbacks and Status API answers.
 * Unknown values are kept as strings by Notification and map to
 * StatusGroup::Unknown.
 */
enum LiqPayStatus: string
{
    case Success = 'success';
    case WaitCompensation = 'wait_compensation';
    case Failure = 'failure';
    case Error = 'error';
    case Reversed = 'reversed';
    case WaitAccept = 'wait_accept';
    case WaitSecure = 'wait_secure';
    case WaitCard = 'wait_card';
    case WaitLc = 'wait_lc';
    case WaitReserve = 'wait_reserve';
    case HoldWait = 'hold_wait';
    case TryAgain = 'try_again';
    case Processing = 'processing';
    case Prepared = 'prepared';
    case InvoiceWait = 'invoice_wait';
    case CashWait = 'cash_wait';
    case WaitQr = 'wait_qr';
    case WaitSender = 'wait_sender';
    case ThreeDsVerify = '3ds_verify';
    case OtpVerify = 'otp_verify';
    case CvvVerify = 'cvv_verify';
    case CaptchaVerify = 'captcha_verify';
    case IvrVerify = 'ivr_verify';
    case PasswordVerify = 'password_verify';
    case PhoneVerify = 'phone_verify';
    case PinVerify = 'pin_verify';
    case SenderappVerify = 'senderapp_verify';
    case Subscribed = 'subscribed';
    case Unsubscribed = 'unsubscribed';

    public function group(): StatusGroup
    {
        return match ($this) {
            self::Success, self::WaitCompensation => StatusGroup::Paid,
            self::Failure, self::Error => StatusGroup::Failed,
            self::WaitAccept, self::WaitSecure, self::WaitCard, self::WaitLc, self::HoldWait => StatusGroup::OnHold,
            self::Reversed => StatusGroup::Reversed,
            self::WaitReserve, self::Subscribed, self::Unsubscribed => StatusGroup::NoteOnly,
            default => StatusGroup::Pending,
        };
    }

    /**
     * Whether a new attempt with a new reference may start. `try_again` means
     * the bank declined and LiqPay lets the buyer retry on the same page, but
     * once the buyer left that page the reference is spent.
     */
    public function allowsNewAttempt(): bool
    {
        return $this === self::TryAgain || $this->group() === StatusGroup::Failed;
    }
}
