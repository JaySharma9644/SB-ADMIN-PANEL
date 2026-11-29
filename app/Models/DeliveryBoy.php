<?php

namespace App\Models;

use App\Helpers\CommonHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\HasTranslations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\DeliveryBoyTranslation;
use App\Models\Role;
use App\Models\Admin;
use App\Traits\LogsActivity;
class DeliveryBoy extends Model
{
    use HasFactory, HasTranslations, SoftDeletes, LogsActivity;

    protected $table = 'delivery_boys';
    protected $translationModel = 'DeliveryBoyTranslation';

    protected $fillable = [
        'name',
        'address',
        'other_payment_information',
        'admin_id',
        'country_id',
        'zone_id',
        'dob',
        'mobile',
        'email',
        'ifsc_code',
        'bank_name',
        'bank_account_number',
        'account_name',
        'status',
        'remark',
        'bonus_type',
        'bonus_percentage',
        'bonus_min_amount',
        'bonus_max_amount',
        'return_bonus_type',
        'return_bonus_percentage',
        'return_bonus_min_amount',
        'return_bonus_max_amount',
    ];

    protected $translationAttributes = [
        'name',
        'address',
        'other_payment_information',
    ];

    protected $translationForeignKey = 'delivery_boy_id';

    protected $translatable = [
        'name',
        'address',
        'other_payment_information',
    ];

    protected $appends = [
        'pending_order_count',
        'profile_url',
        'driving_license_url',
        'national_identity_card_url',
        'translations'
    ];

    protected $hidden = ['updated_at'];

    public static $bonusFixed = 0;
    public static $bonusCommission = 1;
    public static $commission = "Commission";
    public static $fixed = "Fixed/Salaried";

    public static $statusRegistered = 0;
    public static $statusActive = 1;
    public static $statusRejected = 2;
    public static $statusDeactivated = 3;
    public static $statusBlocked = 4;
    public static $statusRemoved = 7;

    public static $Registered = "Registered";
    public static $Active = "Active";
    public static $Rejected = "Rejected";
    public static $Deactivated = "Deactivated";
    public static $Blocked = "Blocked";
    public static $Removed = "Removed";

    public function admin()
    {
        return $this->belongsTo(Admin::class, 'admin_id', 'id');
    }

    public function country()
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class, 'zone_id');
    }

    public function getPendingOrderCountAttribute()
    {
        $ignoreStatus = array(
            OrderStatusList::$paymentPending,
            OrderStatusList::$delivered,
            OrderStatusList::$cancelled,
            OrderStatusList::$returned,
        );
        return Order::where('delivery_boy_id', $this->id)->whereNotIn('active_status', $ignoreStatus)->count();
    }

    public function translations()
    {
        return $this->hasMany(DeliveryBoyTranslation::class, 'delivery_boy_id');
    }

    public function getProfileUrlAttribute()
    {
        if ($this->profile) {
            return asset('storage/' . $this->profile);
        }
        return null;
    }

    /** The rider's ID documents. Stored on the private disk, never under public/. */
    public const DOCUMENTS = ['driving_license', 'national_identity_card'];
    public const DOCUMENT_DISK = 'private';

    public function getDrivingLicenseUrlAttribute()
    {
        return $this->documentUrl('driving_license');
    }

    public function getNationalIdentityCardUrlAttribute()
    {
        return $this->documentUrl('national_identity_card');
    }

    /**
     * Store an uploaded ID document on the private disk and remove the one it replaces
     * (from either disk, as older files are still on the public one until moved).
     */
    public static function storeDocument($request, string $field, ?string $oldPath = null): ?string
    {
        $path = CommonHelper::uploadFile($request, $field, 'delivery_boy/' . $field, null, self::DOCUMENT_DISK);
        if ($path && $oldPath && $oldPath !== $path) {
            CommonHelper::deleteFile($oldPath, self::DOCUMENT_DISK);
            CommonHelper::deleteFile($oldPath, 'public');
        }
        return $path ?: $oldPath;
    }

    /**
     * A link to one ID document that works for 30 minutes, given only to panel staff
     * who may see riders and to the rider themselves. Anyone else (a customer tracking
     * an order, a public page) gets null. The files used to sit at a guessable public
     * URL.
     */
    /** The account goes and nothing personal stays behind. Money history stays, neutrally. */
    public function eraseAccount(Admin $admin): void
    {
        // Nothing personal stays behind in the soft-deleted rows: name, contact, bank
        // details and ID documents go, the money history keeps a neutral record.
        foreach (\App\Models\DeliveryBoy::DOCUMENTS as $document) {
            $path = (string) ($this->getAttributes()[$document] ?? '');
            \App\Helpers\CommonHelper::deleteFile($path, \App\Models\DeliveryBoy::DOCUMENT_DISK);
            \App\Helpers\CommonHelper::deleteFile($path, 'public');
            $this->{$document} = '';
        }
        \App\Helpers\CommonHelper::deleteFile((string) ($this->getAttributes()['profile'] ?? ''));
        foreach (['ifsc_code', 'bank_name', 'bank_account_number', 'account_name', 'other_payment_information', 'profile', 'dob'] as $field) {
            if (array_key_exists($field, $this->getAttributes())) {
                $this->{$field} = null;
            }
        }
        $this->name = 'Deleted rider';
        $this->address = '';
        $this->mobile = 'deleted-' . $this->id;
        $this->save();
        \App\Models\DeliveryBoyTranslation::where('delivery_boy_id', $this->id)->delete();

        \App\Support\TokenRevoker::deletedPanelUser((int) $admin->id);
        $admin->email = 'deleted-rider-' . $admin->id . '@deleted.invalid';
        $admin->username = 'deleted-rider-' . $admin->id;
        $admin->password = bcrypt(\Illuminate\Support\Str::random(40));
        $admin->save();

        $admin->delete();
        $this->delete();
    }

    public function documentUrl(string $field): ?string
    {
        $path = (string) ($this->getAttributes()[$field] ?? '');
        if ($path === '' || !in_array($field, self::DOCUMENTS, true) || !$this->viewerMaySeeDocuments()) {
            return null;
        }
        return \Illuminate\Support\Facades\URL::temporarySignedRoute('rider.document', now()->addMinutes(30), [
            'deliveryBoy' => $this->id,
            'kind'        => $field,
            'file'        => basename($path),
        ]);
    }

    private function viewerMaySeeDocuments(): bool
    {
        try {
            $viewer = auth('api')->user();
        } catch (\Throwable $e) {
            return false;
        }
        if (!$viewer instanceof Admin) {
            return false;
        }
        if ((int) $viewer->id === (int) $this->admin_id || (int) $viewer->role_id === Role::$roleSuperAdmin) {
            return true;
        }
        if ((int) $viewer->role_id === Role::$roleDeliveryBoy) {
            return false;
        }
        $perms = (array) ($viewer->all_permissions ?? []);
        return (bool) array_intersect(['delivery_boy_list', 'delivery_boy_update', 'delivery_boy_create'], $perms);
    }
}
