<?php

require_once("../libphp/top.inc.php");
 
//This checks to see if the current user has admin rights and if not, prints out a message
$q = new DB_Email;

//Delete user
if($_REQUEST['action'] == "delete") {
  if(!isAdmin()) {
    $t = new Template("../libhtml");
    $t->set_file("deny", "deny.html");
    $t->set_var("MESSAGE", "You need to be admin to delete users!");
    $t->parse("OUT", "deny");
    $t->p("OUT");
  }
  else {
    $uid = $_REQUEST['uid'];
    $query = "DELETE FROM `user` WHERE `Id`='$uid' Limit 1";
    $q->query($query);

    $query = "DELETE FROM `rights` WHERE `Userid` = '$uid' Limit 1";
    $q->query($query);

    $query = "DELETE FROM `email` WHERE `Userid` = '$uid'";
    $q->query($query);
  }

  // Update aliases
  $t = new Template("../libhtml");
  $t->set_file("message", "moddone.html");
  $t->set_var("MESSAGE", "User deleted");
  
  if(UpdateMailAliases()) {
    $t->set_var("UPDATE_INFO", "Mail aliases updated successfully");
  }
  else {
    $t->set_var("UPDATE_INFO", "Mail aliases update FAILED!");
  }
  $t->parse("OUT", "message");
  $t->p("OUT");
}
else if($_REQUEST['action'] == "edituser") {
  $q = new DB_Email;
  $Uid = $_REQUEST['uid'];
  $First = $_REQUEST['First'];
  $Last = $_REQUEST['Last'];
  $User = $_REQUEST['User'];
  $RawPass = $_REQUEST['Pass'];
  $NewPass = md5($RawPass);
  $Email = $_REQUEST['Email'];
  $Prefix = $_REQUEST['Prefix'];
  $Domain = $_REQUEST['Domain'];
  $Admin = $_REQUEST['Admin'];
  
  if( ($Uid != $Userid) & (!isAdmin()) ) {
    $t = new Template("../libhtml");
    $t->set_file("deny", "deny.html");
    $t->set_var("MESSAGE", "You need admin rights to edit a Userid that isn't your own!/ The record wasn't updated.");
    $t->parse("OUT", "deny");
    $t->p("OUT");
  }
  else {
    // Check to see if what has changed should cause the aliases to be 
    // regenerated
    $needAliasUpdate=0;
    $needRedoLogin=0;

    $q = new DB_Email;
    $query = "select * from user where Id='$Uid'";
    $q->query($query);

    if($q->next_record()) {
      // Check if email changed, which means we need to regenerate aliases
      if($q->f("Email") != $Email) {
	$needAliasUpdate=1;
      }
    }
    
    // Update the database entry, only set the password if it was changed
    if($RawPass != "") {
      $query = "UPDATE `user` SET `First` = '$First', `Last` = '$Last', `User` = '$User', `Pass` = '$NewPass', `Email` = '$Email', `Domain` = '$Domain', `Prefix` = '$Prefix' WHERE `Id` = '$Uid'";
    }
    else {
      $query = "UPDATE `user` SET `First` = '$First', `Last` = '$Last', `User` = '$User', `Email` = '$Email', `Domain` = '$Domain', `Prefix` = '$Prefix' WHERE `Id` = '$Uid'";
    }
    $q->query($query);

    if(isAdmin()) {
      if($Admin == "on") {
	$query = "UPDATE `rights` SET `Admin` = 'true' WHERE `Userid` = '$Uid' Limit 1";
      }
      else {
	$query = "UPDATE `rights` SET `Admin` = 'false' WHERE `Userid` = '$Uid' Limit 1";
      }   
      $q->query($query);
    }

    // Update aliases
    if($needAliasUpdate) {
      $t = new Template("../libhtml");
      $t->set_file("message", "moddone.html");
      $t->set_var("MESSAGE", "User information updated");
      
      if(UpdateMailAliases()) {
	$t->set_var("UPDATE_INFO", "Mail aliases updated successfully");
      }
      else {
	$t->set_var("UPDATE_INFO", "Mail aliases update FAILED!");
      }
      $t->parse("OUT", "message");
      $t->p("OUT");
    }

    // Update login info if we changed our own password
    if(($Uid == $Userid) && ($RawPass != "")) {
      //  **** Unfortunately this fails because already outputting html
      //   $Pass = $NewPass;
      //   setcookie("pass", $Pass );
      $t = new Template("../libhtml");
      $t->set_file("message", "message.html");
      $t->set_var("MESSAGE", "Password changed, relogin required");
      $t->parse("OUT", "message");
      $t->p("OUT");
      DisplayLoginSn(false);
    }
  }
}
else if($_REQUEST['action'] == "adduser") {
  if(!isAdmin()) {
    $t = new Template("../libhtml");
    $t->set_file("deny", "deny.html");
    $t->set_var("MESSAGE", "You must have admin rights to add a user!");
    $t->parse("OUT", "deny");
    $t->p("OUT");
  }
  else {
    $q = new DB_Email;
    $First = $_REQUEST['First'];
    $Last = $_REQUEST['Last'];
    $User = $_REQUEST['User'];
    $NewPass = md5($_REQUEST['Pass']);
    $Email = $_REQUEST['Email'];
    $Prefix = $_REQUEST['Prefix'];
    $RawDomain = $_REQUEST['Domain'];
    $Admin = $_REQUEST['Admin'];

    if($RawDomain == "") {
      $EmailArr = explode("@", $Email);
      $Domain = $EmailArr[1];
    }
    else {
      $Domain = $RawDomain;
    }
    $query = "INSERT INTO `user` (`First`, `Last`, `User`, `Pass`, `Email`, `Domain`, `Prefix`) VALUES ('$First', '$Last', '$User', '$NewPass', '$Email', '$Domain', '$Prefix')";
   
    $q->query($query);

    $query = "SELECT * FROM `user` WHERE `First` = '$First' AND `Last` = '$Last' AND `User` = '$User' AND `Pass` = '$NewPass' AND `Email` = '$Email'";
  
    $q->query($query);
    $q->next_record();
    $Currentid = $q->f("Id");
  
    if(isAdmin()) {
      if($Admin == "on") {
	$query = "INSERT INTO `rights` (`Userid`, `Admin`) VALUES ('$Currentid', 'true')";
      }
      else {
	$query = "INSERT INTO `rights` (`Userid`, `Admin`) VALUES ('$Currentid', 'false')";
      }   
	
      //Add user to the admin tables Admin 
      $q->query($query);
	
    }

    $t = new Template("../libhtml");
    $t->set_file("user", "message.html");
    $t->set_var("MESSAGE", "Your user was added!");
    $t->parse("OUT", "user");
    $t->p("OUT");
  }
}

  
  $t = new Template("../libhtml");

 # define variables named page and box, referencing files
$t->set_file(array("page" => "displayuser.html","displayuser-row"  => "displayuser-row.html"));

$t->set_block("displayuser-row", "row", "rows");
  
if(isAdmin()) {
    $query = "SELECT * FROM user";
}
else {
    $query = "SELECT * FROM `user` WHERE `Id` = '$Userid'";
}

  $q->query($query);
  
  $color = "lightgrey";
 
if(isAdmin()) {
  while($q->next_record()) {
    $uid = $q->f("Id");
    $t->set_var(array("ID" => $q->f("Id"), 
		      "DELETE" => "<a href='./displayuser.php?action=delete&uid=$uid'><b>Delete</b></a>",
		      "USER" => $q->f("User"), 
		      "FIRST" => $q->f("First"), 
		      "LAST" => $q->f("Last"), 
		      "USER" => $q->f("User"), 
		      "PASS" => $q->f("Pass"), 
		      "EMAIL" => $q->f("Email"), 
		      "PREFIX" => $q->f("Prefix"),
		      "DOMAIN" => $q->f("Domain"),
		      "COLOR" => $color));

    $t->parse("rows", "row", true);
  
    if($color == "white") {
      $color = "lightgrey";
    }
    else {
      $color = "white";
    }
  }
}
else {
  $q->next_record();
  $uid = $q->f("Id");
  $t->set_var(array("ID" => $q->f("Id"), 
		    "DELETE", "",
		    "USER" => $q->f("User"), 
		    "FIRST" => $q->f("First"), 
		    "LAST" => $q->f("Last"), 
		    "USER" => $q->f("User"), 
		    "PASS" => $q->f("Pass"), 
		    "EMAIL" => $q->f("Email"), 
		    "PREFIX" => $q->f("Prefix"),
		    "DOMAIN" => $q->f("Domain"),
		    "COLOR" => $color));
  $t->parse("rows", "row", true);
  
  if($color == "white") {
    $color = "lightgrey";
  }
  else {
    $color = "white";
  }
}

  $t->parse("DATA", array("displayuser-row", "page"));

  # finish out and print it.
  $t->p("DATA");

require_once("../libphp/footer.inc.php");
