<?php
declare(strict_types=1);

namespace SpamDam\Web;

/** An HTTP response built by a controller and sent by App::run(). */
final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(public string $body = '', public int $status = 200, public array $headers = [])
    {
    }

    /** 303 See Other: the browser follows it with a GET (post/redirect/get). */
    public static function redirect(string $location): self
    {
        return new self('', 303, ['Location' => $location]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        // Don't tell visitors which PHP version runs here (expose_php may be on).
        header_remove('X-Powered-By');
        foreach ($this->headers as $k => $v) {
            header("$k: $v");
        }
        echo $this->body;
    }
}
