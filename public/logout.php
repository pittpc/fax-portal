<?php
require dirname(__DIR__) . '/src/bootstrap.php';

if (isPost()) {
    csrfCheck();
    logout();
    flash('success', 'You\'re signed out.');
}
redirect('/login.php');
