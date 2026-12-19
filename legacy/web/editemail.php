<?php

require_once("../libphp/top.inc.php");
   
$q = new DB_Email;

$Fid = $_REQUEST['fid'];
$query = "SELECT * FROM `email` WHERE `Id` = '$Fid'";
$q->query($query);
$q->next_record();
$Desc = htmlspecialchars($q->f("Description"), ENT_QUOTES);
$ActiveField = $q->f("Active");
$Expires = $q->f("Expires");
$DispEmail = htmlspecialchars($q->f("DispEmail"), ENT_QUOTES);

// Active can either be 'true', 'false', or 'webform', sort out into 
// having "CHECKED" or "" in each of Webform and Active, which will
// turn into checkboxes
$Webform = "";
$Active = "";
$Inactive = "";

if($ActiveField == "true") {
  $Active = "CHECKED";
}
else if($ActiveField == "webform") {
  $Webform = "CHECKED";
}
else {
  $Inactive = "CHECKED";
}
$Exparr = explode("/", $Expires);

//Selects the correct option value depending on if the email expires or not
if($Expires == 0) {
    $NEVER = "Checked";
    $EXPIRES = "";
    $ExpM = "";
    $ExpD = "";
    $ExpY = "";
}
else {
    $NEVER = "";
    $EXPIRES = "Checked";
    $ExpM = $Exparr[0];
    $ExpD = $Exparr[1];
    $ExpY = $Exparr[2];
}
	    
// Setup state of logging radio buttons
$Logarr = array("LOGSTATS" => "", "LOGHEADERS" => "", "LOGSPOOL" => "");
$logval = $q->f("Logging");
if($logval == "stats") {
  $Logarr['LOGSTATS'] = "CHECKED";
}
else if($logval == "headers") {
  $Logarr['LOGHEADERS'] = "CHECKED";
}
else if($logval == "spool") {
  $Logarr['LOGSPOOL'] = "CHECKED";
}

$t = new Template("../libhtml");
$t->set_file("user", "editemail.html");
$t->set_var(array("EMAIL" => $DispEmail, 
		  "FID" => $Fid, 
		  "DESC" => $Desc, 
		  "ACTIVE" => $Active, 
		  "INACTIVE" => $Inactive, 
		  "WEBFORM" => $Webform, 
		  "EXPM" => $ExpM, 
		  "EXPD" => $ExpD, 
		  "EXPY" => $ExpY, 
		  "NEVER" => $NEVER, 
		  "EXPIRES" => $EXPIRES));
$t->set_var($Logarr);
$t->parse("OUT", "user");
$t->p("OUT");

require_once("../libphp/footer.inc.php");

?>
