<?php
    $t = new Template("../libhtml");
    $t->set_file("foot", "footer.html");
    $t->parse("OUT", "foot");
    $t->p("OUT");
?>