<?php
declare(strict_types=1);

/**
 * freedns.my - editorial copy for the "other places to get a name" cards.
 *
 * The catalogue itself (inc/partners-data.php) is a list of facts: a name, an address, a repository and
 * whether registrations are open. The paragraphs below are the short, human-written lines a card shows;
 * they are kept here so the fact list stays a fact list and this file is the only thing to edit when a
 * sentence needs changing.
 *
 * Keys are the addresses as they appear in the catalogue. partner_key() is what does the matching, so a
 * change from http to https or a missing trailing slash does not lose the paragraph.
 *
 * Only the eight platforms picked for the home page need copy. Everything else falls back to a neutral
 * line built from its repository or its status, which keeps the directory honest without inventing a
 * description for a service nobody has written about.
 */

function partner_blurbs(): array
{
    return [
        'https://www.dnshe.com/' => [
            'en' => 'A public-interest free subdomain platform run by a youth team in Singapore.',
            'zh' => '由新加坡青年团队运营的公益免费二级域名平台。',
        ],
        'https://nic.eu.org/' => [
            'en' => 'Free eu.org subdomains, reviewed by hand; one of the oldest free registries.',
            'zh' => '老牌免费 eu.org 二级域名，人工审核。',
        ],
        'https://domain.digitalplat.org/' => [
            'en' => 'Free us.kg and dpdns.org names from the DigitalPlat Foundation.',
            'zh' => 'DigitalPlat 基金会提供的 us.kg、dpdns.org 等免费域名。',
        ],
        'https://www.is-a.dev/' => [
            'en' => 'Free .is-a.dev subdomains for developers, registered with a GitHub pull request.',
            'zh' => '开发者免费 .is-a.dev 子域名，通过 GitHub 提交注册。',
        ],
        'https://js.org/' => [
            'en' => 'Free .js.org subdomains for JavaScript projects and libraries.',
            'zh' => 'JavaScript 项目与库专用的免费 .js.org 子域名。',
        ],
        'https://open-domains.net' => [
            'en' => 'A community-run free subdomain service with a straightforward application.',
            'zh' => '社区运营的免费子域名服务，申请流程简单。',
        ],
        'https://pp.ua/' => [
            'en' => 'Free .pp.ua second-level names from NIC.UA, for personal sites.',
            'zh' => 'NIC.UA 提供的免费 .pp.ua 二级域名，适合个人站点。',
        ],
        'https://www.is-a.bot/' => [
            'en' => 'Free .is-a.bot subdomains, registered through GitHub like is-a.dev.',
            'zh' => '与 is-a.dev 类似、通过 GitHub 注册的免费 .is-a.bot 子域名。',
        ],
        'https://www.is-a.software/' => [
            'en' => 'Free .is-a.software subdomains for software projects, registered through GitHub.',
            'zh' => '面向软件项目的免费 .is-a.software 子域名，通过 GitHub 注册。',
        ],
        'https://nic.fj.kg/' => [
            'en' => 'Free fj.kg and other Zerexa Domains suffixes with NS delegation; on freedns.my fj.kg is limited to one per account and the other suffixes are unlimited.',
            'zh' => '免费 fj.kg 等 Zerexa Domains 二级域名，支持 NS 委派；在 freedns.my 上 fj.kg 每个账号限 1 个，其它后缀不限量。',
        ],
        'https://yunamo.com/' => [
            'en' => 'Free yunamo.com subdomains you can point at any host, with no card required.',
            'zh' => '免费 yunamo.com 二级域名，可指向任意主机，无需银行卡。',
        ],
    ];
}

/**
 * The eight cards the home page shows until an operator saves a different list.
 *
 * DNSHE is deliberately not in this list: it already has its own band directly above the cards, and
 * showing the same platform twice would be noise. It remains in the catalogue and can be added back in
 * the back office if the band ever goes away.
 *
 * These are all in the catalogue, so the cards have a status, a repository and a paragraph; if one of
 * them is ever removed from inc/partners-data.php the featured reader still builds a neutral card for
 * it, but this list is the reason the home page is not empty on a fresh installation.
 */
function partner_default_featured(): array
{
    return [
        'https://nic.eu.org/',
        'https://domain.digitalplat.org/',
        'https://www.is-a.dev/',
        'https://js.org/',
        'https://open-domains.net',
        'https://pp.ua/',
        'https://nic.fj.kg/',
        'https://yunamo.com/',
    ];
}
