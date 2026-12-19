<?php

function ReadConfig()
{
  Global $config;
  $contents= file("../spamdam.config");
  $config= array();
  foreach ($contents as $line) {
    $line= trim($line); // Remove newline
    $matches= array();
    if (preg_match("/^\s*#/", $line)) {
      // comment
    } else if (preg_match("/^\s*([^\s:]+):\s*(.*)$/", $line, $matches)) {
      $config[$matches[1]]= $matches[2];
      //print "$matches[1]: $matches[2]<br>\n";
    } else {
      print "Bad line reading spamdam.config.\n";
      exit;
    }
  }
}

ReadConfig();

?>