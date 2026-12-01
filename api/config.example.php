<?php
// Horizon HRMS - database connection.
// Copy this file to config.php and fill in your own MySQL details.
// config.php is git-ignored so real passwords never reach the repository.
const DB_HOST = '127.0.0.1';      // on InfinityFree: the "MySQL Hostname", e.g. sql123.infinityfree.com
const DB_PORT = 3306;
const DB_NAME = 'horizon_hrms';   // on InfinityFree: e.g. if0_12345678_hrms
const DB_USER = 'hrms_app';       // on InfinityFree: e.g. if0_12345678
const DB_PASS = 'change-me';
const APP_TIMEZONE = 'Asia/Manila';

// Required on any public server: a secret phrase asked for when the site is set up
// for the first time, so nobody else can create the administrator account.
// Leave empty only on a private computer.
const SETUP_KEY = '';

// Employee onboarding email. Use a sender from your verified Resend domain.
const RESEND_API_KEY = '';
const EMPLOYEE_MAIL_FROM = '';
const EMPLOYEE_SIGN_IN_URL = '';

// Optional Gmail sender. When configured, Gmail takes precedence over Resend.
const GMAIL_SMTP_USER = '';
const GMAIL_SMTP_APP_PASSWORD = '';

// Optional GIF search in Chat (the GIF button). Get a free API key at developers.giphy.com
// (Create an App > API). Leave empty to turn GIF search off; people can still send .gif files.
const GIPHY_API_KEY = '';
