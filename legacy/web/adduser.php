<?php

require_once("../libphp/top.inc.php");

//This checks to see if the current user has admin rights and if not, prints out a message
if(!isAdmin()) {
    $t = new Template("../libhtml");
    $t->set_file("deny", "deny.html");
    $t->set_var("MESSAGE", "You need admin rights to add a user!");
    $t->parse("OUT", "deny");
    $t->p("OUT");
    
    require_once("../libphp/footer.inc.php");
    die();
}


$t = new Template("../libhtml");
$t->set_file("user", "adduser.html");
$self = $_REQUEST['PHP_SELF'];
$t->set_var(array("SELF" => $self, 
		  "USER" => "", 
		  "FIRST" => "", 
		  "LAST" => "", 
		  "USER" => "", 
		  "PASS" => "", 
		  "EMAIL" => "", 
		  "PREFIX" => "",
		  "ADMIN" => "",
		  "TITLE" => "Add User",
		  "ACTION" => "adduser"));
$t->parse("OUT", "user");
$t->p("OUT");

 
require_once("../libphp/footer.inc.php");

?>