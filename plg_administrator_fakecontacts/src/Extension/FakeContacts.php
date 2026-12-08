<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.fakecontacts
 * @copyright   (C) 2026 Brian Teeman
 * @license     GNU General Public License version 2 or later
 */
namespace Teeman\Plugin\System\FakeContacts\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\Event\SubscriberInterface;
use Joomla\Filesystem\Folder;
use Joomla\CMS\Http\HttpFactory;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Administrator tool for generating dummy Joomla contacts.
 */
final class FakeContacts extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    private ?array $generationResults = null;

    private array $generationMessages = [];

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterDispatch' => 'onAfterDispatch',
            'onAfterRender'   => 'onAfterRender',
        ];
    }

    /**
     * Process the generator submission after the administrator component has dispatched.
     */
    public function onAfterDispatch(): void
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (!$this->isFakeContactsPluginPage() || $input->getMethod() !== 'POST'
            || $input->post->getCmd('fakecontacts_task') !== 'generate') {
            return;
        }

        Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        if (!$app->getIdentity()->authorise('core.manage', 'com_plugins')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $row = $this->getPluginRow();

        if (!$row) {
            return;
        }

        $count = max(1, min(5000, $input->post->getInt('count', 50)));
        $params = new Registry($row->params);

        try {
            $this->generationResults = $this->generate(
                $count,
                (int) $params->get('category_id'),
                (string) $params->get('image_folder', 'images/test-contacts')
            );
        } catch (\Throwable $e) {
            $this->generationMessages[] = $e->getMessage();
        }
    }

    /**
     * Inject the generator interface once Joomla has rendered the administrator page.
     */
    public function onAfterRender(): void
    {
        $app = $this->getApplication();

        if (!$this->isFakeContactsPluginPage()) {
            return;
        }

        $body = $app->getBody();
        $position = strripos($body, '</form>');

        if ($position !== false) {
            $position += strlen('</form>');
            $form = $this->renderGeneratorForm($this->getPluginId());
            $app->setBody(substr($body, 0, $position) . $form . substr($body, $position));
        }
    }

    private function isFakeContactsPluginPage(): bool
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        if (!$app->isClient('administrator') || $input->getCmd('option') !== 'com_plugins'
            || $input->getCmd('view') !== 'plugin' || !$this->getPluginId()) {
            return false;
        }

        $row = $this->getPluginRow();

        return $row && $row->element === 'fakecontacts' && $row->folder === 'system';
    }

    private function getPluginId(): int
    {
        $input = $this->getApplication()->getInput();

        // Joomla's com_plugins edit view uses extension_id; retain id as a fallback.
        return $input->getInt('extension_id') ?: $input->getInt('id');
    }

    private function getPluginRow(): ?object
    {
        $input = $this->getApplication()->getInput();
        $pluginId = $this->getPluginId();

        if (!$pluginId) {
            return null;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['element', 'folder', 'params']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('extension_id') . ' = ' . $pluginId);
        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    private function renderGeneratorForm(int $pluginId): string
    {
        $messages = $this->generationMessages;
        $results = $this->generationResults;

        ob_start();
        ?>
        <form action="index.php?option=com_plugins&amp;view=plugin&amp;layout=edit&amp;extension_id=<?php echo $pluginId; ?>" method="post">
        <fieldset class="options-form mt-4">
            <legend><?php echo Text::_('PLG_SYSTEM_FAKECONTACTS_GENERATOR_TITLE'); ?></legend>
            <p><?php echo Text::_('PLG_SYSTEM_FAKECONTACTS_GENERATOR_DESC'); ?></p>
            <?php if ($messages) : ?>
                <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars(implode(' ', $messages), ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <?php if ($results !== null) : ?>
                <div class="alert alert-info" role="status">
                    <?php echo Text::sprintf('PLG_SYSTEM_FAKECONTACTS_RESULT', $results['created'], $results['failed']); ?>
                </div>
                <?php if ($results['errors']) : ?>
                    <details><summary><?php echo Text::_('PLG_SYSTEM_FAKECONTACTS_ERRORS'); ?></summary><ul>
                        <?php foreach ($results['errors'] as $error) : ?>
                            <li><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></li>
                        <?php endforeach; ?>
                    </ul></details>
                <?php endif; ?>
            <?php endif; ?>
            <div class="control-group">
                <label for="fakecontacts-count"><?php echo Text::_('PLG_SYSTEM_FAKECONTACTS_COUNT_LABEL'); ?></label>
                <input class="form-control" type="number" id="fakecontacts-count" name="count" min="1" max="5000" value="50" required>
            </div>
            <input type="hidden" name="fakecontacts_task" value="generate">
            <?php echo HTMLHelper::_('form.token'); ?>
            <button type="submit" class="btn btn-primary mt-2" name="fakecontacts_submit" value="1"
                onclick="return confirm('<?php echo htmlspecialchars(Text::_('PLG_SYSTEM_FAKECONTACTS_CONFIRM'), ENT_QUOTES, 'UTF-8'); ?>');">
                <?php echo Text::_('PLG_SYSTEM_FAKECONTACTS_GENERATE_BUTTON'); ?>
            </button>
        </fieldset>
        </form>
        <?php

        return (string) ob_get_clean();
    }

    private function generate(int $count, int $categoryId, string $imageFolder): array
    {
        if ($categoryId < 1) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_CATEGORY'));
        }

        $imageFolder = trim(str_replace('\\', '/', $imageFolder), '/');
        if ($imageFolder === '' || str_contains($imageFolder, '..') || str_starts_with($imageFolder, 'media/')) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_FOLDER'));
        }

        $imageDirectory = JPATH_ROOT . '/' . $imageFolder;
        if (!is_dir($imageDirectory) && !Folder::create($imageDirectory)) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_CREATE_FOLDER'));
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $categoryQuery = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('id') . ' = ' . $categoryId)
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_contact'));
        $db->setQuery($categoryQuery);

        if (!(int) $db->loadResult()) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_CATEGORY'));
        }

        $api = HttpFactory::getHttp();
        $url = 'https://randomuser.me/api/?results=' . $count . '&inc=name,location,email,phone,picture,login&noinfo';
        $response = $api->get($url, [], 60);

        if ((int) $response->code !== 200) {
            throw new \RuntimeException(Text::sprintf('PLG_SYSTEM_FAKECONTACTS_ERROR_API', (int) $response->code));
        }

        $payload = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        $people = $payload['results'] ?? [];

        if (!$people) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_NO_PROFILES'));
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
                    throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_NO_AVATAR'));
                }

                $this->downloadAvatar($avatarUrl, $absoluteImage);
                $this->createContact($db, $tableClass, $person, $categoryId, $imageFolder . '/' . $filename);
                $created++;
            } catch (\Throwable $e) {
                $failed++;
                if (is_file($absoluteImage)) {
                    @unlink($absoluteImage);
                }
                $errors[] = Text::sprintf('PLG_SYSTEM_FAKECONTACTS_PROFILE_ERROR', $index + 1, $e->getMessage());
            }
        }

        return ['created' => $created, 'failed' => $failed, 'errors' => $errors];
    }

    private function downloadAvatar(string $url, string $destination): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || !in_array($host, ['randomuser.me', 'www.randomuser.me'], true)) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_AVATAR_URL'));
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
            curl_close($curl);

            if ($body === false) {
                throw new \RuntimeException(Text::sprintf('PLG_SYSTEM_FAKECONTACTS_ERROR_AVATAR_DOWNLOAD', $error));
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
                throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_AVATAR_STREAM'));
            }
        }

        $imageInfo = @getimagesizefromstring($body);

        if ($status !== 200 || strlen($body) < 100 || strlen($body) > 10 * 1024 * 1024 || $imageInfo === false) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_AVATAR_INVALID'));
        }

        if (file_put_contents($destination, $body) === false) {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_AVATAR_SAVE'));
        }
    }

    private function createContact(DatabaseInterface $db, string $tableClass, array $person, int $categoryId, string $imagePath): void
    {
        $first = trim((string) ($person['name']['first'] ?? ''));
        $last = trim((string) ($person['name']['last'] ?? ''));
        $name = trim($first . ' ' . $last);

        if ($name === '') {
            throw new \RuntimeException(Text::_('PLG_SYSTEM_FAKECONTACTS_ERROR_NO_NAME'));
        }

        $location = $person['location'] ?? [];
        $street = $location['street'] ?? [];
        $streetAddress = trim((string) ($street['number'] ?? '') . ' ' . (string) ($street['name'] ?? ''));
        $uuid = preg_replace('/[^a-zA-Z0-9]/', '', (string) ($person['login']['uuid'] ?? bin2hex(random_bytes(8))));
        $alias = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-')) . '-' . substr($uuid, 0, 10);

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
            'created' => Factory::getDate()->toSql(),
            'created_by' => (int) $this->getApplication()->getIdentity()->id,
            'params' => '{}',
            'metadata' => '{}',
        ]);

        if (!$contact->check() || !$contact->store()) {
            throw new \RuntimeException(Text::sprintf('PLG_SYSTEM_FAKECONTACTS_ERROR_SAVE_CONTACT', $contact->getError()));
        }
    }
}
