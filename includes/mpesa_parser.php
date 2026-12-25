<?php

/**
 * Normalize raw phone/reference token into sender_phone or sender_reference.
 */
function mpesaAssignSenderContact(array &$result, string $token): void
{
    $clean = trim($token);
    if ($clean === '') {
        return;
    }

    if (strpos($clean, '*') !== false || preg_match('/^(?:\+?254|0)[17]\d{7,8}$/', $clean)) {
        $result['sender_phone'] = $clean;
    } else {
        $result['sender_reference'] = $clean;
    }
}

/**
 * Ordered list of incoming payment ("payment_received") template matchers.
 * Add new template rules here in priority order as new M-Pesa formats appear.
 */
function mpesaReceivedPaymentMatchers(): array
{
    return [
        // 1. Standard "You have received Ksh... from <NAME> <PHONE_OR_REF> on ..."
        [
            'pattern' => '/You have received\s+Ksh\s*[\d,]+(?:\.\d{1,2})?\s+from\s+(.+?)\s+((?:\+?254|0)\d{2,}\*+\d{2,}|\d{7,15})\s+on/i',
            'extract' => static function (array $m, array &$result): void {
                $result['sender_name'] = trim($m[1]);
                mpesaAssignSenderContact($result, $m[2]);
            },
        ],

        // 2. Lipa na M-Pesa Business / till format: "... received from <PHONE> <SENDER NAME>. New Account balance ..."
        [
            'pattern' => '/\breceived\s+from\s+((?:\+?254|0)\d{8,9})\s+(?![A-Z0-9]+\s*-\s*)(.+?)\.\s*(?:New\s+(?:Account|M-PESA)\s+balance|Transaction\s+cost)/i',
            'extract' => static function (array $m, array &$result): void {
                $result['sender_phone'] = trim($m[1]);
                $result['sender_name'] = trim($m[2]);
            },
        ],

		// 3. Bank-to-Till format: "... received from <CODE>-<BANK/SOURCE>:<REF>. New ... balance ..."
		[
            'pattern' => '/\breceived\s+from\s+(?![A-Z0-9]+-KOPOKOPO\b)([A-Z0-9]+-[^:]+):([^\.]+)\.\s*(?:New\s+(?:Merchant\s+)?(?:Account|M-?PESA)\s+balance|Transaction\s+cost)/i',
			'extract' => static function (array $m, array &$result): void {
				$result['sender_reference'] = trim($m[1] . ':' . $m[2]);
				$parts = explode('-', $m[1], 2);
				$result['sender_name'] = trim($parts[1] ?? $m[1]);
			},
		],

		// 4. Till / Merchant payer format: "... received from <PHONE> <REF_ID> - <NAME>. New Merchant Account Balance ..."
		[
			'pattern' => '/\breceived\s+from\s+((?:\+?254|0)\d{8,9})\s+([A-Z0-9]+)\s*-\s*([^\.]+)\.\s*(?:New\s+(?:Merchant\s+)?(?:Account|M-?PESA)\s+balance|Transaction\s+cost)/i',
			'extract' => static function (array $m, array &$result): void {
				$result['sender_phone'] = trim($m[1]);
				$result['sender_reference'] = trim($m[2]);
				$result['sender_name'] = trim($m[3]);
			},
		],
		
		// 5. KopoKopo merchant format: "... received from <CODE>-<CHANNEL>:<MERCHANT>-<REF>. New ... balance ..."
		[
			'pattern' => '/\breceived\s+from\s+([A-Z0-9]+-[^:]+):([^\.]+)\.\s*(?:New\s+(?:Merchant\s+)?(?:Account|M-?PESA)\s+balance|Transaction\s+cost)/i',
			'extract' => static function (array $m, array &$result): void {
				$source = trim($m[1]);
				$merchantAndRef = trim($m[2]);

				$merchantName = $merchantAndRef;
				$refSuffix = null;

				if (preg_match('/^(.+?)-([A-Z0-9]+)$/i', $merchantAndRef, $parts)) {
					$merchantName = trim($parts[1]);
					$refSuffix = trim($parts[2]);
				}

				$result['sender_name'] = $merchantName;
				$result['sender_reference'] = $refSuffix !== null
					? ($source . ':' . $merchantName . ' (' . $refSuffix . ')')
					: ($source . ':' . $merchantAndRef);
			},
		],
        // Add future payment_received templates below as needed:
        // [
        //     'pattern' => '/.../i',
        //     'extract' => static function (array $m, array &$result): void { ... },
        // ],
    ];
}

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
        . 'Confirmed\.|received\s+Ksh|Ksh\s*[\d,]+(?:\.\d{1,2})?\s+received|sent Ksh|reversed Ksh|'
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

    // Money received (matches any registered payment_received template).
    foreach (mpesaReceivedPaymentMatchers() as $matcher) {
        if (preg_match($matcher['pattern'], $text, $m)) {
            $result['category'] = 'payment_received';
            $result['transaction_type'] = 'payment_received';
            ($matcher['extract'])($m, $result);
            return $result;
        }
    }

    // Fallback for received-payment templates from banks, KopoKopo, and till-to-till
    // that use different wording but still contain a received amount and sender.
    if (preg_match('/(?:\b(?:received|credited)\b.*\bKsh\s*[\d,]+(?:\.\d{1,2})?|\bKsh\s*[\d,]+(?:\.\d{1,2})?.*\b(?:received|credited)\b)/i', $text)) {
        $result['category'] = 'payment_received';
        $result['transaction_type'] = 'payment_received';

        if (preg_match('/\b(?:received|credited)\b.*?\bfrom\s+(.+?)(?:\s+on\s+|\.)/i', $text, $m)) {
            $sender = trim($m[1]);
            if ($sender !== '') {
                mpesaAssignSenderContact($result, $sender);
                if ($result['sender_phone'] === null && $result['sender_reference'] === null) {
                    $result['sender_name'] = $sender;
                }
            }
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

	// Balance notifications (only when not a payment/transfer/reversal/withdrawal/deposit).
	$hasTransactionVerb = preg_match(
		'/\b(?:received|sent|reversed|withdrawn|withdraw|deposited|deposit)\b/i',
		$text
	);

	if (
		!$hasTransactionVerb &&
		preg_match(
			'/^(?:.*?\b)?(?:your\s+(?:account|m-?pesa)\s+balance\s+is|new\s+m-?pesa\s+balance\s+is|m-?pesa\s+balance\s+was)\b/i',
			$text
		)
	) {
		$result['category'] = 'balance_notification';
		return $result;
	}

    // Other recognized M-Pesa message.
    $result['category'] = 'other_mpesa';

    return $result;
}