<?php
/* Frequently asked questions: question, answer, category, order, activate / deactivate, edit, delete. */
$page = [
    'table' => 'faqs', 'file' => 'faqs.php', 'active' => 'faqs', 'title' => 'FAQs', 'one' => 'question', 'audit' => 'faq',
    'intro' => 'Questions and answers for the website.',
    'main' => 'question', 'unique' => 'question', 'detail' => 'answer',
    'fields' => [
        'question' => ['Question', 'text', true, 255, ''],
        'answer'   => ['Answer', 'textarea', true, 5000, ''],
        'category' => ['Category', 'category', false, 100, 'Choose one or type a new one.'],
    ],
];
require __DIR__ . '/includes/content_page.php';
