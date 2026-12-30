<?php namespace ZN\Authentication;
/**
 * ZN PHP Web Framework
 * 
 * "Simplicity is the ultimate sophistication." ~ Da Vinci
 * 
 * @package ZN
 * @license MIT [http://opensource.org/licenses/MIT]
 * @author  Ozan UYKUN [ozan@znframework.com]
 */

use ZN\IS;
use ZN\Base;
use ZN\Config;
use ZN\Singleton;
use ZN\Request\URL;
use ZN\Request\URI;
use ZN\Response\Redirect;
use ZN\Cryptography\Encode;

class ForgotPassword extends UserExtends
{
    /**
     * Email
     * 
     * @param string $email
     */
    public function email(string $email)
    {
        Properties::$parameters['email'] = $email;
    }

    /**
     * Verification
     * 
     * @param string $verification
     * 
     * @return ForgotPassword
     */
    public function verification(string $verification)
    {
        Properties::$parameters['verification'] = $verification;
    }

    /**
     * Password change process
     * 
     * @param string $changePassword
     * 
     * @return ForgotPassword
     */
    public function passwordChangeProcess(string $changePassword = 'before')
    {
        Properties::$parameters['changePassword'] = $changePassword;
    }

    /**
     * Forgot Password
     * 
     * @param string $email          = NULL
     * @param string $returnLinkPath = NULL
     * @param string $changePassword = 'before'
     * 
     * @return bool
     */
    public function do(?string $email = NULL, ?string $returnLinkPath = NULL, string $changePassword = 'before') : bool
    {
        $this->controlPropertiesParameters($email, $verification, $returnLinkPath, $changePassword);

        $row = $this->getUserDataRowByEmail($email);

        if( isset($row->{$this->usernameColumn}) )
        {
            if( ! empty($this->verificationColumn) )
            {
                if( ! $verification || $verification !== $row->{$this->verificationColumn} )
                {
                    return $this->setErrorMessage('verificationOrEmailError');
                }
            }
           
            if( ! IS::url($returnLinkPath) )
            {
                $returnLinkPath = URL::site($returnLinkPath);
            }

            $newPassword    = $this->createRandomNewPassword();
            $encodePassword = $this->getEncryptionPassword($newPassword);

            # If the password is changed before the link is opened, the new password will be the current one.
            $currentPassword = $changePassword === 'before' ? $encodePassword : $row->{$this->passwordColumn};

            $message = $this->getEmailTemplate
            ([
                'user' => $username = $row->{$this->usernameColumn},
                'pass' => $newPassword,
                'url'  => $this->encryptionReturnLink($returnLinkPath, $username, $encodePassword, $currentPassword)
            ], 'ForgotPassword');

            if( $this->sendForgotPasswordEmail($email, $message) )
            {
                if( $changePassword === 'before' )
                {
                    if( $this->updateUserPassword($email, $encodePassword) )
                    {
                        return $this->setSuccessMessage('forgotPasswordSuccess');
                    }

                    return $this->setErrorMessage('updateError'); // @codeCoverageIgnore
                }

                return $this->setSuccessMessage('forgotPasswordSuccess');
            }
            else
            {
                return $this->setErrorMessage('emailError'); // @codeCoverageIgnore
            }
        }
        else
        {
            return $this->setErrorMessage('forgotPasswordError');
        }
    }

    /**
     * Password change complete
     */
    public function passwordChangeComplete(?string $redirect = NULL)
    {
        if( $this->decryptionReturnLink($username, $password) && $this->updateUserPasswordByUsernameAndPassword($username, $password) )
        {
            // @codeCoverageIgnoreStart
            if( $redirect !== NULL )
            {
                new Redirect($redirect);
            }

            return $this->setSuccessMessage('updateProcessSuccess');
            // @codeCoverageIgnoreEnd
        }

        return $this->setErrorMessage('forgotPasswordError');
    }

    /**
     * Protected encryption return link
     * 
     * The last segment starts with the signature of the link.
     */
    protected function encryptionReturnLink($returnLinkPath, $username, $newEncodePassword, $currentPassword)
    {
        return Base::suffix($returnLinkPath) . 
               $this->encodeSegment($username) . '/' . 
               $this->createLinkSignature($username, $newEncodePassword, $currentPassword) . $this->encodeSegment($newEncodePassword);
    }

    /**
     * Protected decryption return link
     * 
     * @return bool - It returns false if the link was not created by the system or has already been used.
     */
    protected function decryptionReturnLink(&$username, &$password) : bool
    {
        $segment   = (string) URI::segment(-1);
        $signature = substr($segment, 0, 64);
        $username  = $this->decodeSegment((string) URI::segment(-2));
        $password  = $this->decodeSegment((string) substr($segment, 64));

        if( $username === '' || $password === '' )
        {
            return false;
        }

        $row = $this->dbClass->where($this->usernameColumn, $username)->get($this->tableName)->row();

        if( ! isset($row->{$this->usernameColumn}) )
        {
            return false;
        }

        return hash_equals($this->createLinkSignature($username, $password, $row->{$this->passwordColumn}), $signature);
    }

    /**
     * Protected create link signature
     * 
     * The signature depends on the current password. Therefore, the link becomes invalid after the password is changed.
     */
    protected function createLinkSignature($username, $newEncodePassword, $currentPassword) : string
    {
        return hash_hmac('sha256', json_encode(array_map('base64_encode', [(string) $username, (string) $newEncodePassword, (string) $currentPassword])), (string) Config::get('Project', 'key'));
    }

    /**
     * Protected encode segment
     */
    protected function encodeSegment($data) : string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Protected decode segment
     */
    protected function decodeSegment(string $data) : string
    {
        return (string) base64_decode(strtr($data, '-_', '+/'));
    }

    /**
     * Protected get user data row by email
     */
    protected function getUserDataRowByEmail($email)
    {
        if( ! empty($this->emailColumn) )
        {
            $this->dbClass->where($this->emailColumn, $email); // @codeCoverageIgnore
        }
        else
        {
            $this->dbClass->where($this->usernameColumn, $email);
        }

        return $this->dbClass->get($this->tableName)->row();
    }

    /**
     * Protected create random new password
     */
    protected function createRandomNewPassword()
    {
        return Encode\RandomPassword::create(10);
    }

    /**
     * Protected send forgot password email
     */
    protected function sendForgotPasswordEmail($receiver, $message)
    {
        $return = Singleton::class('ZN\Email\Sender')
                           ->sender($this->senderMail, $this->senderName)
                           ->receiver($receiver, $receiver)
                           ->subject(Properties::$setEmailTemplateSubject ?? $this->getLang['newYourPassword'])
                           ->content($message)
                           ->send();

        Properties::$setEmailTemplateSubject = NULL;

        return $return;
    }

    /**
     * Protected update user password
     */
    protected function updateUserPassword($email, $password)
    {
        if( ! empty($this->emailColumn) )
        {
            $this->dbClass->where($this->emailColumn, $email, 'and'); // @codeCoverageIgnore
        }
        else
        {
            $this->dbClass->where($this->usernameColumn, $email, 'and');
        }

        return $this->dbClass->update($this->tableName, [$this->passwordColumn => $password]);
    }

    /**
     * Protected update user password with username
     */
    protected function updateUserPasswordByUsernameAndPassword($username, $newPassword)
    {
        return $this->dbClass->where($this->usernameColumn, $username)->update($this->tableName, [$this->passwordColumn => $newPassword]);
    }

    /**
     * Protected control properties parameters
     */
    protected function controlPropertiesParameters(&$email, &$verification, &$returnLinkPath, &$changePassword)
    {
        $email          = Properties::$parameters['email']          ?? $email;
        $verification   = Properties::$parameters['verification']   ?? NULL;
        $returnLinkPath = Properties::$parameters['returnLink']     ?? $returnLinkPath;
        $changePassword = Properties::$parameters['changePassword'] ?? $changePassword;

        Properties::$parameters = [];
    }
}
