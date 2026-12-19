<?php

require_once("../libphp/top.inc.php");
   
$q = new DB_Email;
$uid = $_REQUEST['uid'];
if(!$uid) {
  // Default to editing self
  $uid = $Userid;
}

if(($uid != $Userid) && !isAdmin()) {
  $t = new Template("../libhtml");
  $t->set_file("message", "deny.html");
  $t->set_var("MESSAGE", "Cannot edit other users without administrator privilege");
  $t->parse("MESSAGE", "message");
  $t->p("MESSAGE");
}
else {
  $query = "SELECT * FROM `user` WHERE `Id` = '$uid'";

  $q->query($query);

  if(!$q->next_record()) {
    $t = new Template("../libhtml");
    $t->set_file("message", "deny.html");
    $t->set_var("MESSAGE", "Invalid uid");
    $t->parse("MESSAGE", "message");
    $t->p("MESSAGE");
  }
  else {
    $t = new Template("../libhtml");
    $t->set_file("user", "adduser.html");
    $self = $_REQUEST['PHP_SELF'];
    $t->set_var(array("SELF" => $self, 
		      "USER" => $q->f("User"), 
		      "FIRST" => $q->f("First"), 
		      "LAST" => $q->f("Last"), 
		      "USER" => $q->f("User"), 
		      "PASS" => "", 
		      "EMAIL" => $q->f("Email"), 
		      "PREFIX" => $q->f("Prefix"),
		      "DOMAIN" => $q->f("Domain"),
		      "TITLE" => "Update User",
		      "ACTION" => "edituser&uid=".$uid));

    $query = "SELECT * FROM `rights` WHERE `Userid` = '$uid'";
    $q->query($query);
    $q->next_record();
    $Admin = $q->f("Admin");
    if($Admin == 'true') {
      $Checked = "CHECKED";
    }
    else {
      $Checked = "";
    }
 
    if(isAdmin()) {
      $t->set_var("ADMIN", 		"<TR>
			        <TD>
				   Admin:
				</TD>
		                <TD> 
				   <INPUT TYPE='CHECKBOX' NAME='Admin' $Checked>
				</TD>			     
			        </TR>"
		  );
    }

    $t->parse("OUT", "user");
    $t->p("OUT");
  }
}

require_once("../libphp/footer.inc.php");

?>
