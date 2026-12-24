<?php
/*
 * Nobody should ever see this. If someone does, the web server is showing the whole folder instead of public/,
 * and with it whatever is in storage/.
 */
http_response_code(500);
header('Content-Type: text/plain');
echo "The web root is wrong. Point it at the public folder inside this one.\n\n"
    . "Fix this before anything else: right now stored faxes and the key for saved passwords may be open to anyone.\n";
