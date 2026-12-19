<?php

require_once("../libphp/db_mysql.inc");
require_once("../libphp/template.inc");
require_once("../libphp/db_email.inc");
   
$q = new DB_Email;

$cookie = $_REQUEST['c'];

// Lookup cookie in database to retrieve fake email address
$query = "SELECT * FROM `flare` WHERE `Cookie` = '$cookie'";

$q->query($query);
if(!$q->next_record()) { 	/* No match */
  die("No matching mail ID!");
}
$dayno_disp = $q->f("DaynoDispEmail");
$dd_arr = explode(",", $dayno_disp);
$dayno = $dd_arr[0];
$DispEmail = $dd_arr[1];

// Calculate Uid (User ID) from Feid (Disposable email ID)
$query = "SELECT * FROM `email` WHERE `DispEmail` = '$DispEmail'";

$q->query($query);
if(!$q->next_record()) { 	/* No match */
  die("No matching mail ID!");
}
$Uid = $q->f("Userid");

// Calculate Password hash from User ID
$query = "SELECT * FROM `user` WHERE `Id` = '$Uid'";

$q->query($query);
if(!$q->next_record()) { 	/* No match */
  die("No matching user ID!");
}

// Hash succeeded, take further action 
if($_REQUEST['action'] == "submit") {
  /* Submit the completed form */
  $Sender = $_REQUEST['Sender'];
  $Subject = $_REQUEST['Subject'];
  $Message = $_REQUEST['Message'];

  $mail_To = $q->f("Email");
  $mail_Subject = "SpamDam Flare <$DispEmail>: $Subject";
  $mail_Body = $Message;
  $mail_Header = "From: $Sender\r\nReply-to: $Sender";
  mail($mail_To, $mail_Subject, $mail_Body, $mail_Header);
  /*echo "$mail_To, $mail_Subject, $mail_Body, $mail_Header";*/

  echo "Message sent";
}
else {
  /* Generate the form to submit */

  $t = new Template("../libhtml");
  $t->set_file("user", "editflare.html");
  $t->set_var("COOKIE", $cookie);
  $t->parse("OUT", "user");
  $t->p("OUT");
}

require_once("../libphp/footer.inc.php");

?>
