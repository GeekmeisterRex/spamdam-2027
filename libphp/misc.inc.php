<?php

function Dateoptions($Exp) {
     $date = getdate(time());
	
     switch($Exp) {
     case "1day":
       $expdate = getdate(mktime(0,0,0,$date["mon"], $date["mday"]+1, $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]"; 
     break;

     case "1week":
       $expdate = getdate(mktime(0,0,0,$date["mon"], $date["mday"]+7, $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]";		 
     break;

     case "2week":
       $expdate = getdate(mktime(0,0,0,$date["mon"], $date["mday"]+14, $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]";
     break;

     case "1month":
       $expdate = getdate(mktime(0,0,0,$date["mon"]+1, $date["mday"], $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]";
     break;	 

     case "3month":
       $expdate = getdate(mktime(0,0,0,$date["mon"]+3, $date["mday"], $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]";
     break;

     case "6month":
       $expdate = getdate(mktime(0,0,0,$date["mon"]+6, $date["mday"], $date["year"]));
     $expstr = "$expdate[mon]/$expdate[mday]/$expdate[year]";
     break;

     case "never":
       $expstr = "0";
     break;

     default:
       $expstr = "0";
     }
     return $expstr;
}