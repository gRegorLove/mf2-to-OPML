<?php

declare(strict_types=1);

namespace GregorMorrill\Mf2toOPML;

use DateTime;
use DateTimeZone;
use DomDocument;
use BarnabyWalters\Mf2 as Mf2helper;
use Cache\Adapter\Filesystem\FilesystemCachePool;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Mf2;

class Mf2toOPML
{
    private string $version = '0.0.1';

    const PREFER_DEFAULT = 1;
    const PREFER_ATOM = 1; // alias for PREFER_DEFAULT
    const PREFER_RSS = 2;
    const PREFER_JSONFEED = 3;

    private $pool;

    /**
     * MIME types this tool will prefer, in order
     *
     * @see setPreferredType() to change preference
     */
    private array $types = [
        'application/atom+xml',
        'application/rss+xml',
        'application/feed+json',
        'application/json',
    ];

    public function __construct(
        private string $url,
        private int $preference = self::PREFER_DEFAULT,
        private ?string $html = null
    ) {
        $this->setPreferredType($preference);

        $filesystem = new Filesystem(
            new LocalFilesystemAdapter(__DIR__ . '/storage')
        );
        $this->pool = new FilesystemCachePool($filesystem);
    }

    /**
     * Set the preferred type of feed during feed discovery
     *
     * Defaults to ATOM. Use the constants above when calling this method, e.g.
     *    `$Mf2toOPML->setPreferredType(Mf2toOPML::PREFER_RSS);`
     */
    public function setPreferredType(int $preference): void
    {
        $this->preference = $preference;
        $types = $this->types;

        switch($this->preference) {
            case self::PREFER_RSS:
                array_unshift($types, 'application/rss+xml');
                $this->types = array_unique($types);
                break;

            case self::PREFER_JSONFEED:
                array_unshift($types, 'application/feed+json', 'application/json');
                $this->types = array_unique($types);
                break;
        }
    }

    public function convert()
    {
        // mf2 parsing can return null if not an HTML document.
        // use null coalesce operator to ensure $microformats
        // is always an array

        if ($this->html) {
            die('TODO: parse direct HTML');
            // $microformats = Mf2\parse($this->html, $this->url) ?? [];
        } else {
            $microformats = Mf2\fetch($this->url) ?? [];
        }

        $domain = parse_url($this->url, PHP_URL_HOST);
        $title = sprintf('%s subscription list', $domain);

        $cards = Mf2helper\findMicroformatsByType($microformats, 'h-card');

        $dt = new DateTime();
        $dt->setTimezone(new DateTimeZone('UTC'));

        # create the document
        $dom = new DomDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;

        # create the head element
        $head = $dom->createElement('head');
            $head->appendChild(
                $dom->createElement('title', $title)
            );
            $head->appendChild(
                $dom->createElement('dateCreated', $dt->format('Y-m-d H:i:sO'))
            );

        # create parent outline element
        $outline = $dom->createElement('outline');
        $outline->setAttribute('text', $title);
        $outline->setAttribute('isComment', 'true');

        # create child outline elements for each h-card and append to parent outline
        foreach ($cards as $card) {
            $name = Mf2helper\getPlaintext($card, 'name');
            $url = Mf2helper\getPlaintext($card, 'url');

            $xml_feed = $this->discoverFeed($url);
            if ($xml_feed) {
                $entry = $dom->createElement('outline');
                $entry->setAttribute('text', $name);
                $entry->setAttribute('htmlUrl', $url);

                $entry->setAttribute('xmlUrl', $xml_feed['url']);
                $entry->setAttribute('type', 'rss');
            } else {
                $entry = $dom->createComment(sprintf('could not find xmlUrl for %s', $url));
                // $entry->setAttribute('comment', 'could not find xmlUrl');
            }

            $outline->appendChild($entry);
        }

        # create body element and append parent outline
        $body = $dom->createElement('body');
            $body->appendChild(
                $outline
            );

        # create root opml element
        $opml = $dom->createElement('opml');
        $opml->setAttribute('version', '2.0');

        # append head and body elements to root opml element
        $opml->appendChild($head);
        $opml->appendChild($body);

        $dom->appendChild($opml);
        echo $dom->saveXML();
    }

    private function cacheFeeds(string $url): array
    {
        $cached_alternates = $this->getCache('alternates') ?? [];

        if (array_key_exists($url, $cached_alternates)) {
            // url is in cache, return early
            return $cached_alternates[$url];
        }

        // not in cache; fetch microformats and cache feed URLs
        $microformats = Mf2\fetch($url) ?? [];
        if (!$microformats) {
            return [];
        }

        $alternates = $microformats['rels']['alternate'] ?? [];
        $rel_urls = $microformats['rel-urls'] ?? [];

        $cached_alternates[$url] = array_intersect_key(
            $rel_urls,
            array_flip($alternates)
        );
        $this->saveCache('alternates', $cached_alternates);

        return $cached_alternates[$url];
    }

    private function discoverFeed(
        string $url
    ): ?array {
        $alternates = $this->cacheFeeds($url);

        foreach ($this->types as $mime_type) {
            foreach ($alternates as $url => $properties) {
                if ($properties['type'] == $mime_type) {
                    return compact('url', 'mime_type');
                }
            }
        }

        return null;
    }

    private function getCache(string $key)
    {
        $item = $this->pool->getItem($key);
        if ($item->isHit()) {
            return $item->get();
        }

        return null;
    }

    private function saveCache(
        string $key,
        mixed $data,
        int $expiresAfter = 3600
    ) {
        $item = $this->pool->getItem($key);
        $item->set($data);
        $item->expiresAfter($expiresAfter);
        $this->pool->save($item);

        return $item->get();
    }
}

