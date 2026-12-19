<?php

require_once("../libphp/top.inc.php");
require_once("../libphp/misc.inc.php");
 
$q = new DB_Email;

if($_REQUEST['updatealiases'] == "1") {
  $t = new Template("../libhtml");
  $t->set_file("msg", "message.html");
  if(UpdateMailAliases()) {
    $t->set_var("MESSAGE", "Mail aliases updated successfully");
  }
  else {
    $t->set_var("MESSAGE", "Mail aliases update FAILED!");
  }
  $t->parse("OUT", "msg");
  $t->p("OUT");
}

if($_REQUEST['action'] == "delete") {
  $fid = $_REQUEST['fid'];

  // Get original data for this email
  $query = "select * from email where Id='$fid' and Userid='$Userid' Limit 1";
  $q->query($query);

  $t = new Template("../libhtml");
  $t->set_file("email", "moddone.html");

  if($q->next_record()) {
    // Found matching record, delete it
    $query = "DELETE FROM email WHERE id='$fid' Limit 1";
    $q->query($query);

    $t->set_var("MESSAGE", "Your disposable email address was deleted");
    
    if(UpdateMailAliases()) {
      $t->set_var("UPDATE_INFO", "Mail aliases updated successfully");
    }
    else {
      $t->set_var("UPDATE_INFO", "Mail aliases update FAILED!");
    }
  }
  else {
    $t->set_file("email", "deny.html");
    $t->set_var("MESSAGE", "No matching email id found, no changes made");
  }
    
  $t->parse("OUT", "email");
  $t->p("OUT");
}
else if($_REQUEST['action'] == "addemail") {
  //$Userid = $_REQUEST['id'];
  $Email =  $_REQUEST['Email'];
  $Exp =   $_REQUEST['exp'];
  $Desc =   $_REQUEST['Desc'];
  $Active = $_REQUEST['Active'];
  $Logging = $_REQUEST['Logging'];

  //Create a date string from the option buttons
  $expstr = Dateoptions($Exp);

  $t = new Template("../libhtml");

  // Make sure there isn't already an entry for this email address
  $query = "SELECT * from email WHERE `DispEmail`='$Email'"; 
  $q->query($query);
  if($q->next_record()) {
    // Duplicate!
    $t->set_file("email", "deny.html");
    $t->set_var("MESSAGE", "Duplicate email address $Email, not added");
  }     
  else {
    // Unique, insert it
    $query = "INSERT INTO `email` (`UserId`, `Active`, `Expires`, `DispEmail`, `Description`, `Logging`, `Created`) VALUES ('$Userid', '$Active', '$expstr', '$Email', '$Desc', '$Logging', now())";
	
    //echo "$query";
    $q->query($query);
	
    // This is a hack to make queries summing the statistics work even
    // though nothing has been received yet.  The special
    // LAST_INSERT_ID() function returns the auto_increment Id from
    // the last insert, and is on a per-connection basis, so it will
    // reliably be the Id resulting from the email we just added
    $query = "INSERT INTO `stats` (`DispId`, `Date`, `Active`, `Counter`) VALUES (LAST_INSERT_ID(), '$Active', now(), 0)";
	
    //echo "$query";
    $q->query($query);

    $t->set_file("email", "moddone.html");
    $t->set_var("MESSAGE", "Your disposable email address was added");

    if(UpdateMailAliases()) {
      $t->set_var("UPDATE_INFO", "Mail aliases updated successfully");
    }
    else {
      $t->set_var("UPDATE_INFO", "Mail aliases update FAILED!");
    }
  }
  $t->parse("OUT", "email");
  $t->p("OUT");
}
else if($_REQUEST['action'] == "editemail") {
  // Check to see if what has changed should cause the aliases to be 
  // regenerated
  $needAliasUpdate=0;
		
  $Fid = $_REQUEST['fid'];
  $Email =  $_REQUEST['Email'];
  $ExpM =   $_REQUEST['ExpM'];
  $ExpD =   $_REQUEST['ExpD'];
  $ExpY =   $_REQUEST['ExpY'];
  $Desc =   $_REQUEST['Desc'];
  $Active = $_REQUEST['Active'];
  $Logging = $_REQUEST['Logging'];
  $ExpOption = $_REQUEST['ExpOption'];

  if($ExpOption == "Expires") {
    $Fulldate = $ExpM."/".$ExpD."/".$ExpY;
  }
  else {
    $Fulldate = 0;
  }

  // Get original data for this email
  $query = "select * from email where Id='$Fid' and Userid='$Userid' Limit 1";
  $q->query($query);

  if($q->next_record()) {
    // Check if email changed, which means we need to regenerate aliases
    if($q->f("DispEmail") != $Email) {
      $needAliasUpdate=1;
    }
  
    $query = " UPDATE `email` SET `Active` = '$Active', `Expires` = '$Fulldate', `DispEmail` = '$Email', `Description` = '$Desc', `Logging` = '$Logging' WHERE `id` = '$Fid'";
    $q->query($query);
	
    $t = new Template("../libhtml");
    $t->set_file("email", "moddone.html");
    $t->set_var("MESSAGE", "Your disposable email address was updated");
    
    if($needAliasUpdate) {
      if(UpdateMailAliases()) {
	$t->set_var("UPDATE_INFO", "Mail aliases updated successfully");
      }
      else {
	$t->set_var("UPDATE_INFO", "Mail aliases update FAILED!");
      }
    }
    $t->parse("OUT", "email");
    $t->p("OUT");
  }
  else {
    $t = new Template("../libhtml");
    $t->set_file("deny", "deny.html");
    $t->set_var("MESSAGE", "Invalid mail id, no changes made");
    $t->parse("OUT", "deny");
    $t->p("OUT");
  }    
}

DisplayEmails();

require_once("../libphp/footer.inc.php");
