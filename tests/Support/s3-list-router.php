<?php

declare(strict_types=1);

$token = isset($_GET['continuation-token']) ? (string) $_GET['continuation-token'] : '';
$mode = trim((string) @file_get_contents(__DIR__ . '/mode.txt'));

header('Content-Type: application/xml');

if ($mode === 'fail-second' && $token !== '') {
    http_response_code(500);
    echo '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Error><Code>InternalError</Code><Message>Вторая страница недоступна</Message></Error>';
    return;
}

if ($token === '') {
    echo '<?xml version="1.0" encoding="UTF-8"?>'
        . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Name>bucket</Name><Prefix>snap/</Prefix><KeyCount>2</KeyCount><MaxKeys>2</MaxKeys>'
        . '<IsTruncated>true</IsTruncated><NextContinuationToken>next-page</NextContinuationToken>'
        . '<Contents><Key>snap/backup-20260101-100000.tar.gz</Key>'
        . '<LastModified>2026-01-01T10:00:00.000Z</LastModified><Size>10</Size></Contents>'
        . '<Contents><Key>snap/backup-20260101-100100.tar.gz</Key>'
        . '<LastModified>2026-01-01T10:01:00.000Z</LastModified><Size>10</Size></Contents>'
        . '</ListBucketResult>';

    return;
}

echo '<?xml version="1.0" encoding="UTF-8"?>'
    . '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
    . '<Name>bucket</Name><Prefix>snap/</Prefix><KeyCount>1</KeyCount><MaxKeys>2</MaxKeys>'
    . '<IsTruncated>false</IsTruncated>'
    . '<Contents><Key>snap/backup-20260101-100200.tar.gz</Key>'
    . '<LastModified>2026-01-01T10:02:00.000Z</LastModified><Size>10</Size></Contents>'
    . '</ListBucketResult>';
