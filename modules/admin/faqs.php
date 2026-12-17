<?php
/* Frequently asked questions: question, answer, language, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'faqs', 'file' => 'faqs.php', 'active' => 'faqs', 'title' => 'FAQs', 'one' => 'question', 'audit' => 'faq',
    'intro' => 'Questions and answers for the website. Add each question once for every language.',
    'main' => 'question', 'detail' => 'answer',
    'fields' => [
        'question'      => ['Question', 'text', true, 300, ''],
        'answer'        => ['Answer', 'textarea', true, 5000, ''],
        'language_code' => ['Language', 'language', false, 10, ''],
    ],
];
require __DIR__ . '/includes/content_page.php';
