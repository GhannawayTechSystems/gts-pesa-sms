
<?php

function parseMpesaMessage(string $sms): array
{
    $text = trim(preg_replace('/\s+/', ' ', $sms));

    $result = [
        'is_mpesa' => false,
        'category' => 'unknown',
        'transaction_code' => null,
        'transaction_type' => null,
        'amount' => 0,
        'sender_name' => null,
        'sender_phone' => null,
        'sender_reference' => null,
        'recipient_name' => null,
        'recipient_phone' => null,
        'account_reference' => null,
        'transaction_at' => null
    ];

    // Identify common Safaricom M-Pesa message indicators.
    $isMpesa = preg_match(
        '/M-PESA|M-PESA Account|M-PESA balance|Pochi|Fuliza|'
        . 'Confirmed\.|received Ksh|sent Ksh|reversed Ksh|'
        . 'withdraw Ksh|deposit Ksh/i',
        $text
    );

    if (!$isMpesa) {
        $result['category'] = 'non_mpesa';
        return $result;
    }

    $result['is_mpesa'] = true;

    // Transaction code usually appears at the beginning.
    if (preg_match('/^([A-Z0-9]{8,12})\s+Confirmed/i', $text, $m)) {
        $result['transaction_code'] = strtoupper($m[1]);
    }

    // Amount.
    if (preg_match('/Ksh\s*([\d,]+(?:\.\d{1,2})?)/i', $text, $m)) {
        $result['amount'] = (float) str_replace(',', '', $m[1]);
    }

    // Date and time.
    if (preg_match(
        '/on\s+(\d{1,2}\/\d{1,2}\/\d{2,4})\s+at\s+(\d{1,2}:\d{2}\s*[AP]M)/i',
        $text,
        $m
    )) {
        $date = DateTime::createFromFormat(
            '!d/m/y h:i A',
            $m[1] . ' ' . strtoupper(trim($m[2]))
        );

        if (!$date) {
            $date = DateTime::createFromFormat(
                '!d/m/Y h:i A',
                $m[1] . ' ' . strtoupper(trim($m[2]))
            );
        }

        if ($date) {
            $result['transaction_at'] = $date->format('Y-m-d H:i:s');
        }
    }

    // Money received.
    if (preg_match(
        '/You have received\s+Ksh\s*[\d,]+(?:\.\d{1,2})?\s+from\s+(.+?)\s+((?:\+?254|0)\d{2,}\*+\d{2,}|\d{7,15})\s+on/i',
        $text,
        $m
    )) {
        $result['category'] = 'payment_received';
        $result['transaction_type'] = 'payment_received';
        $result['sender_name'] = trim($m[1]);

        if (strpos($m[2], '*') !== false) {
            $result['sender_phone'] = $m[2];
        } elseif (preg_match('/^(?:\+?254|0)\d{8,9}$/', $m[2])) {
            $result['sender_phone'] = $m[2];
        } else {
            $result['sender_reference'] = $m[2];
        }

        return $result;
    }

    // Money sent to another person.
    if (preg_match('/You have sent\s+Ksh/i', $text)) {
        $result['category'] = 'payment_sent';
        $result['transaction_type'] = 'payment_sent';
        return $result;
    }

    // Reversals.
    if (preg_match('/reversal|reversed|has been reversed/i', $text)) {
        $result['category'] = 'reversal';
        $result['transaction_type'] = 'reversal';
        return $result;
    }

    // Withdrawals.
    if (preg_match('/withdrawn|withdraw Ksh|withdrawal/i', $text)) {
        $result['category'] = 'withdrawal';
        $result['transaction_type'] = 'withdrawal';
        return $result;
    }

    // Deposits.
    if (preg_match('/deposited|deposit Ksh/i', $text)) {
        $result['category'] = 'deposit';
        $result['transaction_type'] = 'deposit';
        return $result;
    }

    // Balance notifications.
    if (preg_match(
        '/account balance|new M-PESA balance|your balance|balance was/i',
        $text
    )) {
        $result['category'] = 'balance_notification';
        return $result;
    }

    // Other recognized M-Pesa message.
    $result['category'] = 'other_mpesa';

    return $result;
}
