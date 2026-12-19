<?php

require_once("../libphp/read_config.inc");

class DB_Email extends DB_Sql {
  var $classname = "DB_Email";

  var $Host;
  var $Database;
  var $User;
  var $Password;
  
  /* public: constructor */
  function DB_Email($query = "") {
    Global $config;
    $this->Host = $config['dbhost'];
    $this->User= $config['dbuser'];
    $this->Password= $config['dbpass'];
    $this->query($query);
    $this->Database= $config['dbname'];
  }

  function haltmsg($msg) {
    printf("</td></table><b>Database error:</b> %s<br>\n", $msg);
    printf("<b>MySQL Error</b>: %s (%s)<br>\n",
	   $this->Errno, $this->Error);
  }
}
?>
