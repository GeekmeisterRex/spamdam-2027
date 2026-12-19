<?php

require_once("../libphp/top.inc.php");
   
   $q = new DB_Email;

     $query = "SELECT Emailnum FROM counter where Id='1'";
     $q->query($query);
     $q->next_record();
     $Emailcount = $q->f("Emailnum");
     $Emailupdate = $Emailcount + 1;
	
     $query = "SELECT * FROM user where Id='$Userid'";
     $q->query($query);
     $q->next_record();
     $Domain = $q->f("Domain");
     $Prefix = $q->f("Prefix");

     $query = "UPDATE counter SET Emailnum = $Emailupdate where
	Id = '1'";
     $q->query($query);
	
     $DispEmail = $Prefix.$Emailcount."@".$Domain;

     $t = new Template("../libhtml");
     $t->set_file("user", "addemail.html");
     $t->set_var(array("EMAIL" => $DispEmail));
     $t->parse("OUT", "user");
     $t->p("OUT");

require_once("../libphp/footer.inc.php");

?>