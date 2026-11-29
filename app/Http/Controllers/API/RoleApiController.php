<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Permission;
use App\Models\PermissionCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

class RoleApiController extends Controller
{
    public function index(){

        $roles = Role::whereNull('branch_id')
            ->where('name', '!=', \App\Models\Role::$roleNameBranch)
            ->get();
        return CommonHelper::responseWithData($roles);
    }

    public function getPermissions(){
        $categories = PermissionCategory::with('permissions')->where('name', '!=', 'branch_panel')->get();
        $data['categories'] = $categories;
        return CommonHelper::responseWithData($data);
    }

    public function save(Request $request){
        $validator = Validator::make($request->all(),[
            'name' => 'required',
        ]);

        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $role = Role::where('name',$request->name)->first();
        if(!$role){
            $role = new Role();
            $role->name = $request->name;
            $role->guard_name = 'web';
            $role->save();

            $role->givePermissionTo($this->permissionsFrom($request));

            return CommonHelper::responseSuccess('role_saved_successfully');

        }else{
            return CommonHelper::responseError('role_already_exist');
        }

    }

    public function edit($id){
        $role = Role::find($id);
        $data = array();
        if($role){
            $categories = PermissionCategory::with('permissions')->where('name', '!=', 'branch_panel')->get();
            $userPermissions = $role->permissions()->pluck('id')->toArray();

            $data['categories'] = $categories;
            $data['user_permissions'] = $userPermissions;
        }
        return CommonHelper::responseWithData($data);
    }


    private function staffRole($id): ?Role
    {
        return Role::whereKey((int) $id)
            ->whereNull('branch_id')
            ->whereNotIn('id', [\App\Models\Role::$roleSuperAdmin, \App\Models\Role::$roleDeliveryBoy, \App\Models\Role::branchRoleId()])
            ->first();
    }

    /** The permissions a role form names: plain ids only, the same list the access check read. */
    private function permissionsFrom(Request $request)
    {
        $ids = array_filter(\Illuminate\Support\Arr::flatten((array) $request->input('permissions', [])), 'is_numeric');

        return Permission::whereIn('id', array_map('intval', $ids))->get();
    }

    public function update(Request $request){
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), ['name' => 'required|string|max:100']);
        if ($validator->fails()) {
            return CommonHelper::responseError($validator->errors()->first());
        }

        $role = $this->staffRole($request->id);

        if($role){
            $role->name = $request->name;
            $role->save();

            $oldPermission = \DB::table('role_has_permissions')
                ->where('role_id',$role->id)
                ->get()->pluck('permission_id')->toArray();
            if(count($oldPermission)>0){
                $oldPermission = Permission::whereIn('id',$oldPermission)->get();
                $role->revokePermissionTo($oldPermission);
            }

            $role->givePermissionTo($this->permissionsFrom($request));
        }

        return CommonHelper::responseSuccess('role_updated_successfully');
    }

    public function delete(Request $request){
        if(isset($request->id)){
            $role = $this->staffRole($request->id);
            if($role){
                $admins = Admin::where('role_id',$role->id)->get()->count();
                if($admins>0){
                    return CommonHelper::responseError('you_cannot_delete_this_role_this_role_assigned_to_users', ['users' => $admins]);
                }
                $role->delete();
                return CommonHelper::responseSuccess('role_deleted_successfully');
            }else{
                return CommonHelper::responseSuccess("Role Already Deleted!");
            }
        }
    }
}
