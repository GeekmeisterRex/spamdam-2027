<?php

require_once("../libphp/db_mysql.inc");
require_once("../libphp/template.inc");
require_once("../libphp/db_email.inc");
require_once("../libphp/read_config.inc");

$Userid;
$Pass; 

function Login($email, $password)
{
  $passmd5 = md5($password);
    
  $q = new DB_Email;
  $query = "select * from user where Email='$email' and Pass='$passmd5'";
    
  $q->query($query);
    
  if($q->next_record()) {
    Global $Pass, $Userid;
      
    $Pass = $q->f("Pass");
    $Userid =  $q->f("Id");
    setcookie("pass", $Pass );
    setcookie("id", $Userid);
    return true;
  }
  else {
    return false;
  }
}

function Logout()
{
    setcookie("pass", "", time() - 3600);
    setcookie("id", "", time() - 3600);
    DisplayLoginSn(true);
}

function DisplayLoginSn($showheader)
{
  $t = new Template("../libhtml");
  if($showheader) {
    $t->set_file("header", "header.html");
    $t->parse("HEADER", "header");
    $t->p("HEADER");
  }

  $t->set_file("login", "login.html");
  $self = $_REQUEST['PHP_SELF'];
  $t->set_var("SELF", $self);
  $t->parse("OUT", "login");
  $t->p("OUT");
  exit();
}

function CheckLogin()
{
  $q = new DB_Email;
   
  Global $Userid, $Pass;
  $Pass = $_REQUEST['pass'];
  $Userid = $_REQUEST['id'];
  $query = "select * from user where Pass='$Pass'";
   
  $q->query($query);

  if($q->next_record()) {
    return true;
  }
  else {
    return false;
  }
}

// From user comment at http://www.php.net/manual/tw/function.rand.php
function randPass($len)
{
  $pw = ''; //intialize to be blank
  for($i=0;$i<$len;$i++)
    {
      switch(rand(1,3))
	{
	case 1: $pw.=chr(rand(48,57));  break; //0-9
	case 2: $pw.=chr(rand(65,90));  break; //A-Z
	case 3: $pw.=chr(rand(97,122)); break; //a-z
	}
    }
  return $pw;
}

function ForgotPassword($email)
{
  Global $config;

  $t = new Template("../libhtml");
  $t->set_file("header", "header.html");
  $t->parse("HEADER", "header");
  $t->p("HEADER");

  $t->set_file("message", "message.html");
    
  // Requesting password
  $q = new DB_Email;
  $query = "select * from user where Email='$email'";
    
  $q->query($query);
    
  if($q->next_record()) {
    // TODO: Generate password
    $newpass = randPass(8);
    $passmd5 = md5($newpass);

    // Update password in database
    $query = " UPDATE `user` SET `Pass` = '$passmd5' WHERE `Email` = '$email'";
    $q->query($query);

    // Generate message body from template
    Global $config;

    $m = new Template("../libhtml");
    $m->set_file("mail", "passwdmail.html");
    $m->set_var(array("EMAIL" => $email, 
		      "PASSWD" => $newpass,
		      "URLBASE" => $config['rooturl']));
    $m->parse("MAIL", "mail");
    $mail_Body = $m->get("MAIL");

    // Mail password to user
    $mail_Subject = "Your SpamDam Password (automated message)";
    $mail_Sender = $config['adminemail'];
    $mail_Header = "From: $mail_Sender\r\nReply-to: $mail_Sender";
    mail($email, $mail_Subject, $mail_Body, $mail_Header);
      
    $t->set_var("MESSAGE", "A new password has been sent to $email");
  }
  else {
    $t->set_var("MESSAGE", "Email address not registered, password request denied");
  }
  $t->parse("MESSAGE", "message");
  $t->p("MESSAGE");

  $t->set_file("login", "login.html");
  $self = $_REQUEST['PHP_SELF'];
  $t->set_var("SELF", $self);
  $t->parse("OUT", "login");
  $t->p("OUT");

  exit();
}

function isAdmin()
{
    $q = new DB_Email; 

    Global $Userid;
    $query = "SELECT * from `rights` where `Userid`='$Userid'";
    
    $q->query($query);
    $q->next_record();
    if($q->f("Admin") == "true") {
	return true;    
    }
    else
    {
	return false;
    }
}  

function UpdateMailAliases()
{
  $exitval=0;
  Global $config;

  // Read configuration for what command to use
  $cmd = $config['aliasmodcmd'];

  // If command not set in configuration, use default
  if ($cmd == "") {
    $cmd = "sudo ../scripts/spamdam-update-aliases.pl";
  }
  system("$cmd", $exitval);
  if($exitval == 0) {
    return true;
  }
  else {
    return false;
  }
}

function DisplayEmails()
{
  Global $Pass, $Userid;

  $t = new Template("../libhtml");

# define variables named page and box, referencing files
  $t->set_file(array("page" => "display.html","display-row"  => "display-row.html"));

  $t->set_block("display-row", "row", "rows");

  // This fails if there are no stats entries for a given email
  // address, which is unfortunate, but I don't know how to fix it.
  // When new addresses are added a gratuitous 0 count entry is added,
  // so new addresses should still show up, but this is a bit of a hack...
  $query = "SELECT user.First, user.Last, email.DispEmail,
  email.Expires,  email.Active, email.Logging, SUM(stats.Counter) as Hits,
  email.Description, email.UserId, email.Id, 
  DATE_FORMAT(email.Created, '%m/%d/%Y') as Created, 
  DATE_FORMAT(email.Updated, '%m/%d/%Y') as Updated FROM
  user, email, stats WHERE user.Id = email.UserId AND email.UserId = $Userid
  AND stats.DispId=email.Id
  GROUP BY DispId ORDER BY email.Updated DESC";
  
  $q = new DB_Email;
  $q->query($query);
  
  $color = "lightgrey";
  while($q->next_record()) {
    $Email = htmlspecialchars($q->f("DispEmail"), ENT_QUOTES); 
    $Desc = htmlspecialchars($q->f("Description"), ENT_QUOTES);
    
    $t->set_var(array("EMAIL" => $Email, 
		      "EXPIRES" => $q->f("Expires"), 
		      "ACTIVE" => $q->f("Active"), 
		      "LOGGING" => $q->f("Logging"), 
		      "HITS" => $q->f("Hits"), 
		      "CREATED" => $q->f("Created"), 
		      "UPDATED" => $q->f("Updated"), 
		      "DESC" => $Desc, 
		      "COLOR" => $color, 
		      "FID" => $q->f("Id")));
    $t->parse("rows", "row", true);
  
    if($color == "white") {
      $color = "lightgrey";
    }
    else {
      $color = "white";
    }
  }

  $t->parse("DATA", array("display-row", "page"));

# finish out and print it.
  $t->p("DATA");
}

    // Check login status
    if($_REQUEST['action'] == "login") {
      $email = $_REQUEST['email'];
      $password = $_REQUEST['pwd'];
      // Check if the user is trying to log in or get their password
      $atype = $_REQUEST['atype'];

      if($atype == "Login") {
	if(!Login($email, $password)) {
	  DisplayLoginSn(true);
	}
      }
      else if($atype == "Forgot Password") {
	ForgotPassword($email);
      }
      else {
	DisplayLoginSn(true);
      }
    }
    elseif($_REQUEST['action'] == "logout") {
      Logout();
    }
    elseif( !CheckLogin() ) {
      DisplayLoginSn(true);
    }

    // If logged in display header and setup navigation links
    $t = new Template("../libhtml");
    $t->set_file("header", "header.html");
    $t->parse("HEADER", "header");
    $t->p("HEADER");

    if(isAdmin()) {
      $t->set_file("nav", "navigation-admin.html");
    }
    else {
      $t->set_file("nav", "navigation.html");
    }
    $t->set_var("UID", $Userid);
    $t->set_var("PHPSELF", $_SERVER['PHP_SELF']);
    $t->parse("OUT", "nav");
    $t->p("OUT");


?>