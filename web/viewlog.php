<?php

require_once("../libphp/top.inc.php");

$q = new DB_Email;
// Get username for retrieving log
  $query = "SELECT User FROM `user` WHERE `Id` = '$Userid'";

  $q->query($query);

  if(!$q->next_record()) {
    $t = new Template("../libhtml");
    $t->set_file("message", "deny.html");
    $t->set_var("MESSAGE", "Invalid uid");
    $t->parse("MESSAGE", "message");
    $t->p("MESSAGE");
  }
  else {
    Global $config;

    $username = $q->f("User");
    $logfile = $config['logdir'] . "/$username.log";

    if($_REQUEST['master'] && isAdmin()) {
      $logfile = $config['logdir'] . "/log";
    }
    print "<pre>";
    readfile($logfile);
    print "</pre>";
  }


require_once("../libphp/footer.inc.php");

?>
