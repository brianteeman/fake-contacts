<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  Sampledata.fakecontacts
 * @copyright   (C) 2026 Brian Teeman
 * @license     GNU General Public License version 2 or later
 */
namespace Teeman\Plugin\SampleData\FakeContacts\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Event\SampleData\GetOverviewEvent;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;
use Joomla\Filesystem\Folder;

/**
 * Sample Data plugin for generating dummy Joomla contacts.
 */
final class FakeContacts extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onSampledataGetOverview'    => 'onSampledataGetOverview',
            'onAjaxSampledataApplyStep1' => 'onAjaxSampledataApplyStep1',
        ];
    }

    /**
     * Add Fake Contacts to the Sample Data module.
     */
    public function onSampledataGetOverview(GetOverviewEvent $event): void
    {
        if (!$this->getApplication()->getIdentity()->authorise('core.create', 'com_contact')) {
            return;
        }

        $data = new \stdClass();
        $data->name = $this->_name;
        $data->title = Text::_('PLG_SAMPLEDATA_FAKECONTACTS_OVERVIEW_TITLE');
        $data->description = Text::_('PLG_SAMPLEDATA_FAKECONTACTS_OVERVIEW_DESC');
        $data->icon = 'users';
        $data->steps = 1;

        $event->addResult($data);
    }

    /**
     * Generate contacts when the Sample Data module applies this sample data.
     */
    public function onAjaxSampledataApplyStep1(AjaxEvent $event): void
    {
        $input = $this->getApplication()->getInput();

        if ($input->get('type') !== $this->_name) {
            return;
        }

        if (!Session::checkToken('get')) {
            $event->addResult([
                'success' => false,
                'message' => Text::_('JINVALID_TOKEN'),
            ]);

            return;
        }

        if (!$this->getApplication()->getIdentity()->authorise('core.create', 'com_contact')) {
            $event->addResult([
                'success' => false,
                'message' => Text::_('JERROR_ALERTNOAUTHOR'),
            ]);

            return;
        }

        $count = max(1, min(5000, (int) $this->params->get('contact_count', 50)));

        try {
            $results = $this->generate(
                $count,
                (int) $this->params->get('category_id'),
                (string) $this->params->get('image_folder', 'images/test-contacts')
            );

            $event->addResult([
                'success' => $results['failed'] === 0,
                'message' => Text::sprintf(
                    'PLG_SAMPLEDATA_FAKECONTACTS_RESULT',
                    $results['created'],
                    $results['failed']
                ),
            ]);
        } catch (\Throwable $e) {
            $event->addResult([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function generate(int $count, int $categoryId, string $imageFolder): array
    {
        if ($categoryId < 1) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_CATEGORY'));
        }

        $imageFolder = trim(str_replace('\\', '/', $imageFolder), '/');
        if ($imageFolder === '' || str_contains($imageFolder, '..') || str_starts_with($imageFolder, 'media/')) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_FOLDER'));
        }

        $imageDirectory = JPATH_ROOT . '/' . $imageFolder;
        if (!is_dir($imageDirectory) && !Folder::create($imageDirectory)) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_CREATE_FOLDER'));
        }

        $db = $this->getDatabase();
        $categoryQuery = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = ' . $categoryId)
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_contact'));
        $db->setQuery($categoryQuery);

        if (!(int) $db->loadResult()) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_CATEGORY'));
        }

        $api = HttpFactory::getHttp();
        $nationalities = $this->params->get('nationalities', ['all']);

        if (!is_array($nationalities)) {
            $nationalities = array_filter(explode(',', (string) $nationalities));
        }

        $supportedNationalities = [
            'AU', 'BR', 'CA', 'CH', 'DE', 'DK', 'ES', 'FI', 'FR', 'GB', 'IE',
            'IN', 'IR', 'MX', 'NL', 'NO', 'NZ', 'RS', 'TR', 'UA', 'US',
        ];

        $nationalities = array_values(array_intersect($nationalities, $supportedNationalities));
        $nationalityParameter = $nationalities ? '&nat=' . implode(',', $nationalities) : '';

        if (in_array('all', (array) $this->params->get('nationalities', ['all']), true)) {
            $nationalityParameter = '';
        }

        $url = 'https://randomuser.me/api/?results=' . $count . '&inc=name,location,email,phone,picture&noinfo' . $nationalityParameter;
        $response = $api->get($url, [], 60);

        if ((int) $response->code !== 200) {
            throw new \RuntimeException(Text::sprintf('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_API', (int) $response->code));
        }

        $payload = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        $people = $payload['results'] ?? [];

        if (!$people) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_NO_PROFILES'));
        }

        require_once JPATH_ADMINISTRATOR . '/components/com_contact/src/Table/ContactTable.php';
        $tableClass = '\\Joomla\\Component\\Contact\\Administrator\\Table\\ContactTable';
        $created = 0;
        $failed = 0;
        $errors = [];

        foreach ($people as $index => $person) {
            $filename = 'contact-' . bin2hex(random_bytes(8)) . '.jpg';
            $absoluteImage = $imageDirectory . '/' . $filename;

            try {
                $avatarUrl = (string) ($person['picture']['large'] ?? '');
                if ($avatarUrl === '') {
                    throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_NO_AVATAR'));
                }

                $this->downloadAvatar($avatarUrl, $absoluteImage);
                $this->createContact($db, $tableClass, $person, $categoryId, $imageFolder . '/' . $filename);
                $created++;
            } catch (\Throwable $e) {
                $failed++;
                if (is_file($absoluteImage)) {
                    @unlink($absoluteImage);
                }
                $errors[] = Text::sprintf('PLG_SAMPLEDATA_FAKECONTACTS_PROFILE_ERROR', $index + 1, $e->getMessage());
            }
        }

        return ['created' => $created, 'failed' => $failed, 'errors' => $errors];
    }

    private function downloadAvatar(string $url, string $destination): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || !in_array($host, ['randomuser.me', 'www.randomuser.me'], true)) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_AVATAR_URL'));
        }

        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'Joomla-FakeContacts/1.0',
            ]);
            $body = curl_exec($curl);
            $error = curl_error($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

            if ($body === false) {
                throw new \RuntimeException(Text::sprintf('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_AVATAR_DOWNLOAD', $error));
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 45,
                    'follow_location' => 1,
                    'max_redirects' => 5,
                    'header' => "User-Agent: Joomla-FakeContacts/1.0\r\n",
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;

            foreach ($http_response_header ?? [] as $header) {
                if (preg_match('#^HTTP/\\S+\\s+(\\d{3})#i', $header, $matches)) {
                    $status = (int) $matches[1];
                }
            }

            if ($body === false) {
                throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_AVATAR_STREAM'));
            }
        }

        $imageInfo = @getimagesizefromstring($body);

        if ($status !== 200 || strlen($body) < 100 || strlen($body) > 10 * 1024 * 1024 || $imageInfo === false) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_AVATAR_INVALID'));
        }

        if (file_put_contents($destination, $body) === false) {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_AVATAR_SAVE'));
        }
    }

    private function createContact($db, string $tableClass, array $person, int $categoryId, string $imagePath): void
    {
        $first = trim((string) ($person['name']['first'] ?? ''));
        $last = trim((string) ($person['name']['last'] ?? ''));
        $name = trim($first . ' ' . $last);

        if ($name === '') {
            throw new \RuntimeException(Text::_('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_NO_NAME'));
        }

        $location = $person['location'] ?? [];
        $street = $location['street'] ?? [];
        $streetAddress = trim((string) ($street['number'] ?? '') . ' ' . (string) ($street['name'] ?? ''));
        $alias = OutputFilter::stringURLSafe($name);

        $contact = new $tableClass($db);
        $contact->bind([
            'name' => $name,
            'alias' => $alias,
            'user_id' => 0,
            'catid' => $categoryId,
            'published' => 1,
            'access' => 1,
            'language' => '*',
            'con_position' => '',
            'address' => $streetAddress,
            'suburb' => (string) ($location['city'] ?? ''),
            'state' => (string) ($location['state'] ?? ''),
            'country' => (string) ($location['country'] ?? ''),
            'postcode' => (string) ($location['postcode'] ?? ''),
            'telephone' => (string) ($person['phone'] ?? ''),
            'email_to' => (string) ($person['email'] ?? ''),
            'image' => $imagePath,
            'misc' => 'Test contact generated automatically for display testing.',
            'created' => \Joomla\CMS\Factory::getDate()->toSql(),
            'created_by' => (int) $this->getApplication()->getIdentity()->id,
            'params' => '{}',
            'metadata' => '{}',
        ]);

        if (!$contact->check() || !$contact->store()) {
            throw new \RuntimeException(Text::sprintf('PLG_SAMPLEDATA_FAKECONTACTS_ERROR_SAVE_CONTACT', $contact->getError()));
        }
    }
}
